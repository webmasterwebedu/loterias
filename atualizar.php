<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/import_service.php';

$isCli = (PHP_SAPI === 'cli');

// Execução via CLI (ex: cron job: php atualizar.php [--full])
if ($isCli) {
    $forcarCompleto = in_array('--full', $argv ?? [], true);
    foreach (array_keys(getLoteriasConfig()) as $chave) {
        try {
            $res = sincronizarLoteria($pdo, $chave, $forcarCompleto);
            echo "[{$res['nome']}] ({$res['modo']}) {$res['mensagem']} (Último: {$res['ultimo']})\n";
        } catch (Throwable $e) {
            error_log("Erro CLI ao sincronizar $chave: " . $e->getMessage());
            fwrite(STDERR, "[$chave] ERRO: {$e->getMessage()}\n");
        }
    }
    exit(0);
}

// Execução via Web
$autorizado = verificarAutorizacaoAdmin();
$csrfToken = getCsrfToken();
$erroAuth = '';
$avisoRateLimit = '';
$resultadosSync = [];

// Logout administrativo
if (isset($_GET['sair']) && $autorizado) {
    unset($_SESSION['admin_autenticado']);
    header('Location: atualizar.php');
    exit;
}

// Login via formulário
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sync_token']) && !$autorizado) {
    if (!validarCsrfToken($_POST['csrf_token'] ?? null)) {
        $erroAuth = 'Sessão expirada. Recarregue a página e tente novamente.';
    } else {
        $erroAuth = 'Token de acesso inválido.';
    }
}

// Execução da sincronização (apenas via POST autenticado + CSRF)
if ($autorizado && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['executar_sync'])) {
    if (!validarCsrfToken($_POST['csrf_token'] ?? null)) {
        $avisoRateLimit = 'Token CSRF inválido. Recarregue a página e tente novamente.';
    } else {
        $lockFile = sys_get_temp_dir() . '/loterias_sync.lock';
        $fp = fopen($lockFile, 'c+');
        if ($fp === false || !flock($fp, LOCK_EX | LOCK_NB)) {
            $avisoRateLimit = 'Já existe uma sincronização em andamento. Aguarde alguns segundos.';
        } else {
            $ultimaExec = (int)stream_get_contents($fp);
            $forcarCompleto = !empty($_POST['forcar_completo']);
            $cooldown = 30; // segundos entre sincronizações web

            if (!$forcarCompleto && $ultimaExec > 0 && (time() - $ultimaExec) < $cooldown) {
                $restante = $cooldown - (time() - $ultimaExec);
                $avisoRateLimit = "Aguarde {$restante}s antes de sincronizar novamente.";
            } else {
                set_time_limit(300);
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, (string)time());

                $alvo = $_POST['loteria'] ?? 'todas';
                $loterias = getLoteriasConfig();
                $chaves = ($alvo === 'todas') ? array_keys($loterias) : (isset($loterias[$alvo]) ? [$alvo] : []);

                foreach ($chaves as $chave) {
                    try {
                        $resultadosSync[] = [
                            'ok'  => true,
                            'res' => sincronizarLoteria($pdo, $chave, $forcarCompleto),
                        ];
                    } catch (Throwable $e) {
                        error_log("Erro ao sincronizar $chave: " . $e->getMessage());
                        $resultadosSync[] = [
                            'ok'   => false,
                            'nome' => $loterias[$chave]['nome'],
                            'erro' => 'Falha ao consultar API ou gravar dados.',
                        ];
                    }
                }
            }
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}

$tokenPadraoAtivo = (SYNC_TOKEN === 'ALTERE_ESTE_TOKEN_SECRETO');
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sincronização de Resultados - HG</title>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background: #f4f4f9; padding: 20px; margin: 0; }
        .card { background: #fff; padding: 24px; border-radius: 12px; max-width: 600px; margin: 20px auto; box-shadow: 0 4px 15px rgba(0,0,0,0.08); }
        .item { padding: 12px; border-bottom: 1px solid #eee; }
        .item:last-child { border-bottom: none; }
        .btn { background: #FF6B00; color: #fff; border: none; padding: 12px 18px; border-radius: 8px; font-weight: bold; cursor: pointer; width: 100%; font-size: 15px; }
        .btn:hover { background: #e05e00; }
        .input { width: 100%; padding: 12px; border: 1px solid #ccc; border-radius: 8px; box-sizing: border-box; margin-bottom: 12px; font-size: 15px; }
        .alert { padding: 12px; border-radius: 8px; margin-bottom: 15px; font-size: 14px; }
        .alert-warn { background: #fff3cd; color: #856404; border: 1px solid #ffeeba; }
        .alert-err { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .ok { color: #1e7e34; }
        .err { color: #c0392b; }
        label { display: block; margin-bottom: 8px; font-size: 14px; color: #333; }
    </style>
</head>
<body>
<?php include __DIR__ . '/menu.php'; ?>

<div class="card">
    <h2 style="color:#FF6B00; margin-top:0;">🔄 Sincronização Inteligente</h2>

    <?php if ($tokenPadraoAtivo): ?>
        <div class="alert alert-warn">
            <strong>Atenção de Segurança:</strong> O token padrão ainda está ativo em <code>config.php</code>. Altere <code>SYNC_TOKEN</code> antes de publicar em produção.
        </div>
    <?php endif; ?>

    <?php if (!$autorizado): ?>
        <?php if ($erroAuth !== ''): ?>
            <div class="alert alert-err"><?php echo e($erroAuth); ?></div>
        <?php endif; ?>
        <p style="color:#555; font-size:14px;">Informe o token administrativo para sincronizar os resultados com a API:</p>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
            <input type="password" name="sync_token" class="input" placeholder="Token de sincronização" required autocomplete="current-password">
            <button type="submit" class="btn">Autenticar</button>
        </form>
    <?php else: ?>
        <?php if ($avisoRateLimit !== ''): ?>
            <div class="alert alert-warn"><?php echo e($avisoRateLimit); ?></div>
        <?php endif; ?>

        <form method="post" style="margin-bottom:20px;">
            <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
            <input type="hidden" name="executar_sync" value="1">
            <label>
                Loteria:
                <select name="loteria" class="input" style="margin-top:5px;">
                    <option value="todas">Todas (Lotofácil, Mega-Sena e Quina)</option>
                    <?php foreach (getLoteriasConfig() as $chave => $cfg): ?>
                        <option value="<?php echo e($chave); ?>"><?php echo e($cfg['nome']); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label style="margin-bottom:15px;">
                <input type="checkbox" name="forcar_completo" value="1">
                Forçar reimportação completa do histórico (mais lento)
            </label>
            <button type="submit" class="btn">Executar Sincronização</button>
        </form>

        <?php foreach ($resultadosSync as $item): ?>
            <div class="item">
                <?php if ($item['ok']): $r = $item['res']; ?>
                    <strong><?php echo e($r['nome']); ?>:</strong>
                    <span class="ok"><?php echo e($r['mensagem']); ?></span>
                    <small style="color:#666; display:block;">Modo: <?php echo e($r['modo']); ?> | Último concurso: <?php echo e($r['ultimo']); ?></small>
                <?php else: ?>
                    <strong><?php echo e($item['nome']); ?>:</strong>
                    <span class="err"><?php echo e($item['erro']); ?></span>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <div style="margin-top:15px; display:flex; justify-content:space-between; font-size:14px;">
            <a href="index.php" style="color:#FF6B00;">Voltar ao início</a>
            <a href="atualizar.php?sair=1" style="color:#777;">Encerrar sessão</a>
        </div>
    <?php endif; ?>
</div>
</body>
</html>
