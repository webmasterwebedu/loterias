<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/import_service.php';

if (!verificarAutorizacaoAdmin()) {
    http_response_code(403);
    die('Acesso negado.');
}

echo "<pre>";
echo "=== DIAGNÓSTICO ===\n\n";
echo "PHP OK - Versão: " . e(phpversion()) . "\n";
echo "cURL: " . (function_exists('curl_init') ? "OK" : "INDISPONÍVEL") . "\n\n";

try {
    foreach (getLoteriasConfig() as $cfg) {
        $tabela = $cfg['tabela'];
        $total = (int)$pdo->query("SELECT COUNT(*) FROM `$tabela`")->fetchColumn();
        $ultimo = (int)$pdo->query("SELECT COALESCE(MAX(concurso), 0) FROM `$tabela`")->fetchColumn();
        echo e($cfg['nome']) . ": $total registros (último concurso: $ultimo)\n";
    }
} catch (Throwable $e) {
    error_log('Erro no diagnóstico: ' . $e->getMessage());
    echo "MySQL ERRO: falha ao consultar tabelas.\n";
}

echo "\n=== FIM ===";
echo "</pre>";
