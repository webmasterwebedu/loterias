<?php
// import_service.php - Serviço centralizado de importação e sincronização de resultados

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(403);
    exit('Acesso direto negado.');
}

/**
 * Verifica se a requisição atual tem autorização para executar importações ou diagnósticos.
 * Aceita execução via CLI, sessão autenticada, header X-Sync-Token ou parâmetro POST/GET token.
 */
function verificarAutorizacaoAdmin(): bool
{
    if (PHP_SAPI === 'cli') {
        return true;
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start([
            'cookie_httponly' => true,
            'cookie_samesite' => 'Strict',
            'use_strict_mode' => true,
        ]);
    }

    if (!empty($_SESSION['admin_autenticado']) && $_SESSION['admin_autenticado'] === true) {
        return true;
    }

    $tokenRecebido = $_SERVER['HTTP_X_SYNC_TOKEN']
        ?? $_POST['sync_token']
        ?? $_GET['token']
        ?? '';

    if ($tokenRecebido !== '' && hash_equals(SYNC_TOKEN, (string)$tokenRecebido)) {
        $_SESSION['admin_autenticado'] = true;
        return true;
    }

    return false;
}

/**
 * Gera ou valida token CSRF para formulários administrativos.
 */
function getCsrfToken(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start([
            'cookie_httponly' => true,
            'cookie_samesite' => 'Strict',
            'use_strict_mode' => true,
        ]);
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validarCsrfToken(?string $token): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Realiza requisição HTTPS segura com cURL e decodifica JSON.
 */
function fetchJsonFromApi(string $url, int $timeout = 30): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('Falha ao inicializar cURL.');
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_USERAGENT      => 'LoteriasSync/2.0',
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ]);

    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0 || $body === false) {
        throw new RuntimeException("Erro de comunicação com a API: $err");
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        throw new RuntimeException("API retornou HTTP $httpCode para $url");
    }

    $dados = json_decode($body, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($dados)) {
        throw new RuntimeException('Resposta JSON inválida da API: ' . json_last_error_msg());
    }

    return $dados;
}

/**
 * Converte data DD/MM/AAAA para YYYY-MM-DD validando com checkdate.
 */
function converterDataSorteio(?string $dataOriginal): ?string
{
    if (empty($dataOriginal)) {
        return null;
    }
    $partes = explode('/', trim($dataOriginal));
    if (count($partes) !== 3) {
        return null;
    }
    [$dia, $mes, $ano] = $partes;
    if (!ctype_digit($dia) || !ctype_digit($mes) || !ctype_digit($ano)) {
        return null;
    }
    $d = (int)$dia;
    $m = (int)$mes;
    $y = (int)$ano;
    if (!checkdate($m, $d, $y)) {
        return null;
    }
    return sprintf('%04d-%02d-%02d', $y, $m, $d);
}

/**
 * Normaliza e valida um registro de concurso vindo da API.
 */
function normalizarRegistroApi(array $res, array $cfg): ?array
{
    if (!isset($res['concurso']) || !isset($res['dezenas']) || !isset($res['data'])) {
        return null;
    }

    $concurso = filter_var($res['concurso'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($concurso === false) {
        return null;
    }

    $dataSql = converterDataSorteio((string)$res['data']);
    if ($dataSql === null) {
        return null;
    }

    $listaDezenas = is_array($res['dezenas'])
        ? $res['dezenas']
        : explode(',', (string)$res['dezenas']);

    $normalizadas = [];
    foreach ($listaDezenas as $dz) {
        $dzStr = trim((string)$dz);
        if (!ctype_digit($dzStr)) {
            continue;
        }
        $n = (int)$dzStr;
        if ($n >= $cfg['min_num'] && $n <= $cfg['max_num']) {
            $normalizadas[$n] = str_pad((string)$n, 2, '0', STR_PAD_LEFT);
        }
    }

    if (count($normalizadas) < $cfg['qtd_dezenas']) {
        return null;
    }

    ksort($normalizadas, SORT_NUMERIC);

    return [
        'concurso' => $concurso,
        'data'     => $dataSql,
        'dezenas'  => implode(',', $normalizadas),
    ];
}

/**
 * Persiste uma lista de resultados no banco dentro de uma transação usando prepared statement único.
 */
function salvarResultadosEmLote(PDO $pdo, string $tabela, array $registros): array
{
    $inseridos = 0;
    $ignorados = 0;

    if (empty($registros)) {
        return ['inseridos' => 0, 'ignorados' => 0];
    }

    $sql = "INSERT IGNORE INTO `$tabela` (concurso, data_sorteio, dezenas) VALUES (?, ?, ?)";
    $stmt = $pdo->prepare($sql);

    $pdo->beginTransaction();
    try {
        foreach ($registros as $reg) {
            $stmt->execute([$reg['concurso'], $reg['data'], $reg['dezenas']]);
            if ($stmt->rowCount() > 0) {
                $inseridos++;
            } else {
                $ignorados++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['inseridos' => $inseridos, 'ignorados' => $ignorados];
}

/**
 * Sincronização inteligente e incremental de uma loteria:
 * - Consulta o último concurso no banco.
 * - Verifica /latest primeiro para evitar baixar todo o histórico sem necessidade.
 * - Se houver pequena defasagem (<= 10), busca apenas os concursos faltantes.
 * - Se banco estiver vazio, defasagem > 10 ou $forcarCompleto = true, importa o histórico completo.
 */
function sincronizarLoteria(PDO $pdo, string $chave, bool $forcarCompleto = false): array
{
    $loterias = getLoteriasConfig();
    if (!isset($loterias[$chave])) {
        throw new InvalidArgumentException("Loteria inválida: $chave");
    }

    $cfg = $loterias[$chave];
    $tabela = $cfg['tabela'];
    $baseUrl = "https://loteriascaixa-api.herokuapp.com/api/{$cfg['api_slug']}";

    $ultimoLocal = (int)$pdo->query("SELECT COALESCE(MAX(concurso), 0) FROM `$tabela`")->fetchColumn();
    $registrosValidos = [];
    $modo = 'incremental';

    if ($ultimoLocal > 0 && !$forcarCompleto) {
        $latest = fetchJsonFromApi("$baseUrl/latest", 15);
        $ultimoApi = isset($latest['concurso']) ? (int)$latest['concurso'] : 0;

        if ($ultimoApi > 0 && $ultimoApi <= $ultimoLocal) {
            return [
                'nome'      => $cfg['nome'],
                'modo'      => 'up_to_date',
                'ultimo'    => $ultimoLocal,
                'inseridos' => 0,
                'ignorados' => 0,
                'invalidos' => 0,
                'mensagem'  => "Já atualizado no concurso $ultimoLocal.",
            ];
        }

        $diferenca = $ultimoApi - $ultimoLocal;
        if ($ultimoApi > 0 && $diferenca === 1) {
            $norm = normalizarRegistroApi($latest, $cfg);
            if ($norm !== null) {
                $registrosValidos[] = $norm;
            }
            $invalidos = ($norm === null) ? 1 : 0;
            $salvos = salvarResultadosEmLote($pdo, $tabela, $registrosValidos);

            return [
                'nome'      => $cfg['nome'],
                'modo'      => 'latest',
                'ultimo'    => $ultimoApi,
                'inseridos' => $salvos['inseridos'],
                'ignorados' => $salvos['ignorados'],
                'invalidos' => $invalidos,
                'mensagem'  => $salvos['inseridos'] > 0
                    ? "Concurso $ultimoApi inserido com sucesso."
                    : "Concurso $ultimoApi já constava na base.",
            ];
        }

        if ($ultimoApi > 0 && $diferenca > 1 && $diferenca <= 10) {
            $invalidos = 0;
            for ($c = $ultimoLocal + 1; $c < $ultimoApi; $c++) {
                try {
                    $item = fetchJsonFromApi("$baseUrl/$c", 15);
                    $norm = normalizarRegistroApi($item, $cfg);
                    if ($norm !== null) {
                        $registrosValidos[] = $norm;
                    } else {
                        $invalidos++;
                    }
                } catch (Throwable $e) {
                    error_log("Falha ao buscar concurso $c de {$cfg['nome']}: " . $e->getMessage());
                    $invalidos++;
                }
            }
            $normLatest = normalizarRegistroApi($latest, $cfg);
            if ($normLatest !== null) {
                $registrosValidos[] = $normLatest;
            } else {
                $invalidos++;
            }

            $salvos = salvarResultadosEmLote($pdo, $tabela, $registrosValidos);
            return [
                'nome'      => $cfg['nome'],
                'modo'      => 'lacuna',
                'ultimo'    => $ultimoApi,
                'inseridos' => $salvos['inseridos'],
                'ignorados' => $salvos['ignorados'],
                'invalidos' => $invalidos,
                'mensagem'  => "{$salvos['inseridos']} novo(s) concurso(s) sincronizado(s) (faixa " . ($ultimoLocal + 1) . "–$ultimoApi).",
            ];
        }
    }

    // Fallback: banco vazio, lacuna > 10 concursos ou sincronização completa forçada
    $modo = 'completo';
    $lista = fetchJsonFromApi("$baseUrl/", 60);
    if (isset($lista['concurso'])) {
        $lista = [$lista];
    }

    $invalidos = 0;
    foreach ($lista as $item) {
        if (!is_array($item)) {
            $invalidos++;
            continue;
        }
        $norm = normalizarRegistroApi($item, $cfg);
        if ($norm !== null) {
            $registrosValidos[] = $norm;
        } else {
            $invalidos++;
        }
    }

    $salvos = salvarResultadosEmLote($pdo, $tabela, $registrosValidos);
    $novoUltimo = (int)$pdo->query("SELECT COALESCE(MAX(concurso), 0) FROM `$tabela`")->fetchColumn();

    return [
        'nome'      => $cfg['nome'],
        'modo'      => $modo,
        'ultimo'    => $novoUltimo,
        'inseridos' => $salvos['inseridos'],
        'ignorados' => $salvos['ignorados'],
        'invalidos' => $invalidos,
        'mensagem'  => "{$salvos['inseridos']} novo(s) inserido(s), {$salvos['ignorados']} já existente(s).",
    ];
}
