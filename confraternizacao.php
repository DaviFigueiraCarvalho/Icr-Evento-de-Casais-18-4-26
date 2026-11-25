<?php
// Inscrição da confraternização: R$ 20 sozinho, R$ 50 família (qualquer quantidade)
error_reporting(E_ALL);
ini_set('display_errors', 0);
header("Content-Type: application/json");

require __DIR__ . '/lib.php';

const VALOR_SOZINHO = 20;
const VALOR_FAMILIA = 50;
const CELULAS = ["Matriz (São João de Meriti | BF)", "300", "Duque de Caxias", "Mesquita-RJ", "Queimados - Nova Iguaçu"];

// GET ?codigo=XXXX -> {"pago": bool}. Consulta o Mercado Pago, então funciona sem webhook (localhost).
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $conn = db();
    $stmt = $conn->prepare("SELECT status, mp_order_id AS mp_id FROM Confraternizacao_Virada_26_27 WHERE codigo = ?");
    $stmt->execute([$_GET['codigo'] ?? '']);
    $i = $stmt->fetch();
    if (!$i) responder(["pago" => false], 404);
    try {
        if ($i['status'] === 'pendente' && $i['mp_id']) $i['status'] = sincronizarPagamento($conn, $i['mp_id']);
    } catch (Exception $e) { error_log($e->getMessage()); }
    responder(["pago" => $i['status'] === 'pago']);
}

$d = lerJson();

// Pagar depois: acha a inscrição mais recente pelo telefone e devolve o Pix (reaproveita o pendente ou gera outro).
if (($d['acao'] ?? '') === 'pagar') {
    try {
        $conn = db();
        $stmt = $conn->prepare("SELECT codigo, nome, valor, status, mp_order_id FROM Confraternizacao_Virada_26_27 WHERE telefone = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([formatarTelefone($d['telefone'] ?? '')]);
        $i = $stmt->fetch();
        if (!$i) responder(["status" => "error", "message" => "Não encontramos inscrição com esse telefone."]);
        try {
            if ($i['status'] !== 'pago' && $i['mp_order_id']) $i['status'] = sincronizarPagamento($conn, $i['mp_order_id']);
        } catch (Exception $e) { error_log($e->getMessage()); }
        $resp = ["status" => "success", "codigo" => $i['codigo'], "valor" => (float) $i['valor'], "nome" => explode(' ', $i['nome'])[0]];
        if ($i['status'] === 'pago') responder($resp + ["pago" => true]);
        try {
            if ($i['status'] === 'pendente' && $i['mp_order_id']) {
                $pm = mpChamar('GET', '/v1/orders/' . urlencode($i['mp_order_id']))['transactions']['payments'][0]['payment_method'];
                $resp["pix"] = ['copia_cola' => $pm['qr_code'], 'qr_base64' => $pm['qr_code_base64']];
            }
        } catch (Exception $e) { error_log($e->getMessage()); }
        if (empty($resp["pix"])) {
            $conn->prepare("UPDATE Confraternizacao_Virada_26_27 SET status = 'pendente' WHERE codigo = ? AND status <> 'pago'")->execute([$i['codigo']]);
            $resp["pix"] = criarPix($conn, $i['codigo'], $i['nome'], $i['valor'], $i['codigo'] . '-' . time());
        }
        responder($resp);
    } catch (Exception $e) {
        error_log("Confraternizacao pagar: " . $e->getMessage());
        responder(["status" => "error", "message" => "Não foi possível gerar o Pix agora. Tente novamente em instantes."]);
    }
}

$nome = trim($d['nome'] ?? '');
$telefone = formatarTelefone($d['telefone'] ?? '');
$celula = trim($d['celula'] ?? '');
$sozinho = !empty($d['sozinho']);
$adultos = $sozinho ? 1 : max(1, min(30, (int) ($d['adultos'] ?? 1)));
$criancas = $sozinho ? 0 : max(0, min(30, (int) ($d['criancas'] ?? 0)));

if (!$nome || strlen(preg_replace('/\D/', '', $telefone)) < 10 || !in_array($celula, CELULAS, true)) {
    responder(["status" => "error", "message" => "Preencha todos os campos obrigatórios."]);
}

$valor = $sozinho ? VALOR_SOZINHO : VALOR_FAMILIA;

try {
    $conn = db();
    $codigo = gerarCodigo();
    $conn->prepare("INSERT INTO Confraternizacao_Virada_26_27 (codigo, nome, telefone, celula, sozinho, adultos, criancas, valor) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$codigo, $nome, $telefone, $celula, (int) $sozinho, $adultos, $criancas, $valor]);

    $resp = ["status" => "success", "codigo" => $codigo, "valor" => $valor];
    try {
        $resp["pix"] = criarPix($conn, $codigo, $nome, $valor);
    } catch (Exception $e) {
        error_log("Confraternizacao Pix: " . $e->getMessage()); // inscrição fica salva, só sem Pix
    }
    responder($resp);
} catch (PDOException $e) {
    error_log("Confraternizacao: " . $e->getMessage());
    responder(["status" => "error", "message" => "Erro ao salvar a inscrição. Tente novamente em instantes."]);
}
