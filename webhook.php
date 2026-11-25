<?php
// O Mercado Pago avisa aqui (evento "Order"). Não confiamos no corpo: consultamos o pedido na API pelo id.
require __DIR__ . '/lib.php';
$id = $_GET['data_id'] ?? $_GET['id'] ?? (json_decode(file_get_contents('php://input'), true)['data']['id'] ?? null);
if ($id && preg_match("/^[A-Za-z0-9_-]+$/", (string) $id)) {
    try { sincronizarPagamento(db(), $id); } catch (Exception $e) { error_log($e->getMessage()); http_response_code(500); exit; }
}
http_response_code(200);
