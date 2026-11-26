<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/import_service.php';

if (!verificarAutorizacaoAdmin()) {
    http_response_code(403);
    die('Acesso negado. Utilize atualizar.php ou envie o header X-Sync-Token.');
}

set_time_limit(600);

try {
    $res = sincronizarLoteria($pdo, 'lotofacil', true);
    echo "<div style='background:#d4edda; color:#155724; padding:20px; border-radius:10px; margin-top:20px; font-family:sans-serif;'>";
    echo "<h3>✅ IMPORTAÇÃO CONCLUÍDA!</h3>";
    echo e($res['mensagem']) . " (Último concurso: <strong>" . e($res['ultimo']) . "</strong>)";
    echo "<br><br><a href='conferir.php' style='display:inline-block; padding:10px 20px; background:#155724; color:white; text-decoration:none; border-radius:5px;'>VOLTAR PARA O SIMULADOR</a>";
    echo "</div>";
} catch (Throwable $e) {
    error_log('Erro em importar_tudo.php: ' . $e->getMessage());
    http_response_code(500);
    die('Erro ao importar Lotofácil. Verifique os logs do servidor.');
}
