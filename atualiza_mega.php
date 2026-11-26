<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/import_service.php';

if (!verificarAutorizacaoAdmin()) {
    http_response_code(403);
    die('Acesso negado. Utilize atualizar.php ou envie o header X-Sync-Token.');
}

try {
    $res = sincronizarLoteria($pdo, 'megasena', false);
    echo "<div style='font-family:sans-serif; padding:20px; border:1px solid #27ae60; background:#eafaf1; color:#27ae60; border-radius:10px;'>";
    echo "<h3>✅ Sincronização Mega-Sena</h3>";
    echo e($res['mensagem']) . " (Último concurso: <strong>" . e($res['ultimo']) . "</strong>)";
    echo "<br><br><a href='conferir_mega.php'>Voltar para o Simulador Mega</a>";
    echo "</div>";
} catch (Throwable $e) {
    error_log('Erro em atualiza_mega.php: ' . $e->getMessage());
    http_response_code(500);
    die('Erro ao sincronizar Mega-Sena. Verifique os logs do servidor.');
}
