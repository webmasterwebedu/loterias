<?php
// config.php

// 1. Logs em arquivo, sem expor erros na tela em produção
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// 2. Cabeçalhos de segurança HTTP (quando executado via web)
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-XSS-Protection: 1; mode=block');
}

// 3. Configurações do banco e token administrativo (suporta variáveis de ambiente)
$host = getenv('DB_HOST') ?: 'localhost';
$db   = getenv('DB_NAME') ?: 'banco';
$user = getenv('DB_USER') ?: 'suser';
$pass = getenv('DB_PASS') ?: 'senha aqui';

// Token secreto para proteger importações/atualizações e diagnóstico.
// IMPORTANTE: Altere para uma senha forte ou defina a variável de ambiente LOTERIAS_SYNC_TOKEN.
if (!defined('SYNC_TOKEN')) {
    define('SYNC_TOKEN', getenv('LOTERIAS_SYNC_TOKEN') ?: 'ALTERE_ESTE_TOKEN_SECRETO');
}

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$db;charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    error_log('Erro crítico de conexão MySQL: ' . $e->getMessage());
    http_response_code(500);
    die('Erro interno ao conectar ao banco de dados. Tente novamente mais tarde.');
}

/**
 * Escapa saída HTML para prevenir XSS.
 */
function e($valor): string
{
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Catálogo centralizado das loterias suportadas (whitelist).
 */
function getLoteriasConfig(): array
{
    return [
        'lotofacil' => [
            'nome'        => 'Lotofácil',
            'tabela'      => 'resultados_lotofacil',
            'api_slug'    => 'lotofacil',
            'min_num'     => 1,
            'max_num'     => 25,
            'qtd_dezenas' => 15,
        ],
        'megasena' => [
            'nome'        => 'Mega-Sena',
            'tabela'      => 'resultados_megasena',
            'api_slug'    => 'megasena',
            'min_num'     => 1,
            'max_num'     => 60,
            'qtd_dezenas' => 6,
        ],
        'quina' => [
            'nome'        => 'Quina',
            'tabela'      => 'resultados_quina',
            'api_slug'    => 'quina',
            'min_num'     => 1,
            'max_num'     => 80,
            'qtd_dezenas' => 5,
        ],
    ];
}

/**
 * Normaliza e valida dezenas de um jogo/sorteio.
 * Retorna array de strings com 2 dígitos (ex: ['01', '05', ...]) ou null se inválido.
 */
function validarDezenas(string $entrada, int $minNum, int $maxNum, int $qtdEsperada): ?array
{
    $partes = preg_split('/[\s,;]+/', trim($entrada), -1, PREG_SPLIT_NO_EMPTY);
    if (!$partes) {
        return null;
    }

    $validas = [];
    foreach ($partes as $p) {
        if (!ctype_digit($p)) {
            return null;
        }
        $n = (int)$p;
        if ($n < $minNum || $n > $maxNum) {
            return null;
        }
        $validas[$n] = str_pad((string)$n, 2, '0', STR_PAD_LEFT);
    }

    if (count($validas) !== $qtdEsperada) {
        return null;
    }

    ksort($validas, SORT_NUMERIC);
    return array_values($validas);
}
