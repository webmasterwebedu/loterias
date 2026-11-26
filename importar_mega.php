<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/import_service.php';

if (!verificarAutorizacaoAdmin()) {
    http_response_code(403);
    die('Acesso negado. Utilize atualizar.php ou envie o header X-Sync-Token.');
}

set_time_limit(600);

try {
    $res = sincronizarLoteria($pdo, 'megasena', true);
    echo '✅ Sucesso! ' . e($res['mensagem']) . ' (Último concurso: <strong>' . e($res['ultimo']) . '</strong>)';
} catch (Throwable $e) {
    error_log('Erro em importar_mega.php: ' . $e->getMessage());
    http_response_code(500);
    die('Erro ao importar Mega-Sena. Verifique os logs do servidor.');
}
