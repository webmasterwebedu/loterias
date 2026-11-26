<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/import_service.php';

$isCli = (PHP_SAPI === 'cli');

// Execução via CLI (ex: php atualizar.php [--full])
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
$autorizadoAdmin = verificarAutorizacaoAdmin();
$csrfToken = getCsrfToken();
$erroAuth = '';
$avisoCooldown = '';
$resultadosSync = [];

if (isset($_GET['sair']) && $autorizadoAdmin) {
    unset($_SESSION['admin_autenticado']);
    header('Location: atualizar.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sync_token']) && !$autorizadoAdmin) {
    if (!validarCsrfToken($_POST['csrf_token'] ?? null)) {
        $erroAuth = 'Sessão expirada. Recarregue a página e tente novamente.';
    } else {
        $erroAuth = 'Token de acesso inválido.';
    }
}

// Atualização pública (somente incremental + CSRF + cooldown de 5 min) ou administrativa
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['executar_sync'])) {
    if (!validarCsrfToken($_POST['csrf_token'] ?? null)) {
        $avisoCooldown = 'Sessão expirada. Recarregue a página e tente novamente.';
    } else {
        $forcarCompleto = ($autorizadoAdmin && !empty($_POST['forcar_completo']));
        $cooldown = $autorizadoAdmin ? 15 : 300; // 5 minutos para visitantes, 15s para admin

        $lockFile = sys_get_temp_dir() . '/loterias_sync.lock';
        $fp = fopen($lockFile, 'c+');
        if ($fp === false || !flock($fp, LOCK_EX | LOCK_NB)) {
            $avisoCooldown = 'Já existe uma atualização em andamento. Aguarde alguns segundos.';
        } else {
            $ultimaExec = (int)stream_get_contents($fp);
            if (!$forcarCompleto && $ultimaExec > 0 && (time() - $ultimaExec) < $cooldown) {
                $restante = $cooldown - (time() - $ultimaExec);
                $avisoCooldown = "Os resultados já foram verificados recentemente. Aguarde {$restante}s para tentar novamente.";
            } else {
                set_time_limit($forcarCompleto ? 300 : 60);
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, (string)time());

                $loterias = getLoteriasConfig();
                $alvo = ($autorizadoAdmin && isset($_POST['loteria'])) ? $_POST['loteria'] : 'todas';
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
                            'erro' => 'Falha temporária ao consultar a API.',
                        ];
                    }
                }
            }
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Atualizar Resultados - HG</title>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background: #f4f4f9; padding: 20px; margin: 0; }
        .card { background: #fff; padding: 24px; border-radius: 12px; max-width: 600px; margin: 20px auto; box-shadow: 0 4px 15px rgba(0,0,0,0.08); }
        .item { padding: 12px; border-bottom: 1px solid #eee; }
        .item:last-child { border-bottom: none; }
        .btn { background: #FF6B00; color: #fff; border: none; padding: 12px 18px; border-radius: 8px; font-weight: bold; cursor: pointer; width: 100%; font-size: 15px; }
        .btn:hover { background: #e05e00; }
        .btn-sec { background: #2c3e50; margin-top: 8px; }
        .input { width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 8px; box-sizing: border-box; margin-bottom: 10px; font-size: 14px; }
        .alert { padding: 12px; border-radius: 8px; margin-bottom: 15px; font-size: 14px; }
        .alert-warn { background: #fff3cd; color: #856404; border: 1px solid #ffeeba; }
        .alert-err { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .ok { color: #1e7e34; }
        .err { color: #c0392b; }
        details { margin-top: 20px; border-top: 1px solid #eee; padding-top: 12px; font-size: 13px; color: #666; }
        summary { cursor: pointer; font-weight: bold; }
        label { display: block; margin-bottom: 8px; font-size: 14px; color: #333; }
    </style>
</head>
<body>
<?php include __DIR__ . '/menu.php'; ?>

<div class="card">
    <h2 style="color:#FF6B00; margin-top:0;">🔄 Atualizar Resultados</h2>
    <p style="color:#555; font-size:14px;">Clique abaixo para verificar e salvar os sorteios mais recentes da Lotofácil, Mega-Sena e Quina.</p>

    <?php if ($avisoCooldown !== ''): ?>
        <div class="alert alert-warn"><?php echo e($avisoCooldown); ?></div>
    <?php endif; ?>

    <form method="post" style="margin-bottom:15px;">
        <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
        <input type="hidden" name="executar_sync" value="1">

        <?php if ($autorizadoAdmin): ?>
            <label>
                Loteria:
                <select name="loteria" class="input" style="margin-top:5px;">
                    <option value="todas">Todas (Lotofácil, Mega-Sena e Quina)</option>
                    <?php foreach (getLoteriasConfig() as $chave => $cfg): ?>
                        <option value="<?php echo e($chave); ?>"><?php echo e($cfg['nome']); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label style="margin-bottom:12px;">
                <input type="checkbox" name="forcar_completo" value="1">
                Forçar reimportação completa do histórico (admin)
            </label>
        <?php endif; ?>

        <button type="submit" class="btn">Atualizar Últimos Resultados</button>
    </form>

    <?php foreach ($resultadosSync as $item): ?>
        <div class="item">
            <?php if ($item['ok']): $r = $item['res']; ?>
                <strong><?php echo e($r['nome']); ?>:</strong>
                <span class="ok"><?php echo e($r['mensagem']); ?></span>
                <small style="color:#666; display:block;">Último concurso: <?php echo e($r['ultimo']); ?></small>
            <?php else: ?>
                <strong><?php echo e($item['nome']); ?>:</strong>
                <span class="err"><?php echo e($item['erro']); ?></span>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>

    <div style="margin-top:15px; display:flex; justify-content:space-between; font-size:14px;">
        <a href="index.php" style="color:#FF6B00;">Voltar ao início</a>
        <?php if ($autorizadoAdmin): ?>
            <a href="atualizar.php?sair=1" style="color:#777;">Sair do modo admin</a>
        <?php endif; ?>
    </div>

    <?php if (!$autorizadoAdmin): ?>
        <details<?php echo ($erroAuth !== '') ? ' open' : ''; ?>>
            <summary>Opções administrativas</summary>
            <?php if ($erroAuth !== ''): ?>
                <div class="alert alert-err" style="margin-top:10px;"><?php echo e($erroAuth); ?></div>
            <?php endif; ?>
            <form method="post" style="margin-top:10px;">
                <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                <input type="password" name="sync_token" class="input" placeholder="Token administrativo" required autocomplete="current-password">
                <button type="submit" class="btn btn-sec">Desbloquear modo admin</button>
            </form>
        </details>
    <?php endif; ?>
</div>
</body>
</html>
