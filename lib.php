<?php
// Funções compartilhadas: configuração, banco

date_default_timezone_set('America/Sao_Paulo');


// Variáveis de ambiente (VPS/Dokploy); em desenvolvimento caem para o arquivo .env
function env($chave, $padrao = '') {
    static $arquivo = null;
    $arquivo ??= @parse_ini_file(__DIR__ . '/.env') ?: [];
    $v = getenv($chave);
    return $v !== false && $v !== '' ? $v : ($arquivo[$chave] ?? $padrao);
}

// APP_ENV=dev | prod (padrão prod, o lado seguro)
function ehDev() {
    return strtolower(env('APP_ENV', 'prod')) === 'dev';
}

function config() {
    return [
        'db' => ['host' => env('DB_HOST', 'localhost'), 'port' => env('DB_PORT', 3306), 'nome' => env('DB_NAME'), 'usuario' => env('DB_USER'), 'senha' => env('DB_PASS')],
        // Em dev, usa as credenciais de teste do Mercado Pago se existirem
        'mp' => ['access_token' => (ehDev() ? env('MP_ACCESS_TOKEN_TEST') : '') ?: env('MP_ACCESS_TOKEN'),'email_pagador' => env('MP_EMAIL_PAGADOR', 'inscricoes@icravivalista.com.br')],
    ];
}
function responder($dados, $codigoHttp = 200) {
    http_response_code($codigoHttp);
    echo json_encode($dados);
    exit;
}

function lerJson() {
    $data = json_decode(file_get_contents("php://input"), true);
    if (!is_array($data)) {
        responder(["status" => "error", "message" => "Dados não recebidos"]);
    }
    return $data;
}

function conectar($c) {
    $conn = new PDO("mysql:host={$c['host']};port={$c['port']};charset=utf8mb4", $c['usuario'], $c['senha'], [PDO::ATTR_TIMEOUT => 5]);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    if (!empty($c['criar'])) $conn->exec("CREATE DATABASE IF NOT EXISTS `{$c['nome']}` CHARACTER SET utf8mb4");
    $conn->exec("USE `{$c['nome']}`");
    return $conn;
}

function db() {
    static $conn = null;
    if ($conn === null) {
        $c = config()['db'];
        $dev = ehDev();
        // Em dev: se o .env aponta para localhost ou o servidor do .env falha, usa o MySQL local (XAMPP).
        // Padrão do XAMPP (root sem senha); sobrescreva com DB_LOCAL_* no .env.
        $local = ['host' => '127.0.0.1', 'port' => env('DB_LOCAL_PORT', 3306), 'nome' => env('DB_LOCAL_NAME', 'icrbf_eventos'),
                  'usuario' => env('DB_LOCAL_USER', 'root'), 'senha' => env('DB_LOCAL_PASS', ''), 'criar' => true];
        $usaLocal = $dev && in_array($c['host'], ['localhost', '127.0.0.1', '::1'], true);
        if (!$usaLocal) {
            try { $conn = conectar($c); }
            catch (PDOException $e) { if (!$dev) throw $e; error_log("DB do .env falhou, usando local: " . $e->getMessage()); $usaLocal = true; }
        }
        if ($usaLocal) $conn = conectar($local);
        $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $conn->exec("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'");
        $conn->exec("SET time_zone = '-03:00'");
        garantirTabela($conn);
    }
    return $conn;
}


function gerarCodigo() {
    $alfabeto = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $codigo = '';
    for ($i = 0; $i < 8; $i++) {
        $codigo .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
    }
    return $codigo;
}

// Mesma máscara usada no formulário: (00) 00000-0000
function formatarTelefone($valor) {
    $n = substr(preg_replace('/\D/', '', $valor), 0, 11);
    if (strlen($n) > 7) return '(' . substr($n, 0, 2) . ') ' . substr($n, 2, 5) . '-' . substr($n, 7);
    if (strlen($n) > 2) return '(' . substr($n, 0, 2) . ') ' . substr($n, 2);
    if (strlen($n) > 0) return '(' . $n;
    return '';
}

function garantirTabela($conn) {
    $conn->exec("CREATE TABLE IF NOT EXISTS Confraternizacao_Virada_26_27 (
        id INT AUTO_INCREMENT PRIMARY KEY,
        codigo VARCHAR(12) NOT NULL,
        nome VARCHAR(120) NOT NULL,
        telefone VARCHAR(20) NOT NULL,
        celula VARCHAR(120) NOT NULL,
        sozinho TINYINT(1) NOT NULL,
        adultos TINYINT UNSIGNED NOT NULL,
        criancas TINYINT UNSIGNED NOT NULL,
        valor DECIMAL(10,2) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pendente',
        mp_order_id VARCHAR(40) NULL,
        criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_order (mp_order_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

// Chamada à API do Mercado Pago. Retorna o JSON decodificado (ou lança Exception).
function mpChamar($metodo, $caminho, $corpo = null, $idempotencia = null) {
    $headers = ['Authorization: Bearer ' . config()['mp']['access_token'], 'Content-Type: application/json'];
    if ($idempotencia) $headers[] = 'X-Idempotency-Key: ' . $idempotencia;
    $ch = curl_init('https://api.mercadopago.com' . $caminho);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
    ]);
    if ($corpo) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($corpo));
    $resp = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = json_decode((string) $resp, true);
    if ($http < 200 || $http >= 300 || !is_array($json)) {
        throw new Exception("Mercado Pago HTTP $http: " . substr((string) $resp, 0, 300));
    }
    return $json;
}

// Cria o pedido (Orders API) com pagamento Pix. Valor e código vêm do banco, nunca do navegador.
function criarPix($conn, $codigo, $nome, $valor, $idempotencia = null) {
    $c = config();
    $v = number_format((float) $valor, 2, '.', '');
    $corpo = [
        'type' => 'online',
        'processing_mode' => 'automatic',
        'total_amount' => $v,
        'external_reference' => $codigo,
        'description' => 'Confraternização ICR ' . $codigo,
        'payer' => ['email' => $c['mp']['email_pagador'], 'first_name' => explode(' ', $nome)[0]],
        'transactions' => ['payments' => [[
            'amount' => $v,
            'payment_method' => ['id' => 'pix', 'type' => 'bank_transfer'],
            'expiration_time' => 'P1D',
        ]]],
    ];
    $o = mpChamar('POST', '/v1/orders', $corpo, $idempotencia ?: $codigo);
    $conn->prepare("UPDATE Confraternizacao_Virada_26_27 SET mp_order_id = ? WHERE codigo = ?")->execute([$o['id'], $codigo]);
    $pm = $o['transactions']['payments'][0]['payment_method'];
    return ['copia_cola' => $pm['qr_code'], 'qr_base64' => $pm['qr_code_base64']];
}

// Consulta o pedido no Mercado Pago e grava o status. Idempotente; nunca rebaixa um 'pago'.
function sincronizarPagamento($conn, $mpId) {
    $o = mpChamar('GET', '/v1/orders/' . urlencode((string) $mpId));
    $st = $o['status'] ?? '';
    $status = $st === 'processed' ? 'pago' : (in_array($st, ['failed', 'expired', 'canceled', 'cancelled', 'refunded'], true) ? 'cancelado' : 'pendente');
    $conn->prepare("UPDATE Confraternizacao_Virada_26_27 SET status = ? WHERE mp_order_id = ? AND status <> 'pago'")->execute([$status, $mpId]);
    return $status;
}
