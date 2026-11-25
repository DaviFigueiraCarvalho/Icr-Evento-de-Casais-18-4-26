<?php
// Painel das inscrições da confraternização. Login e senha vêm do arquivo .env
session_start();
require __DIR__ . '/lib.php';

$usuario = env('ADMIN_USUARIO');
$senha = env('ADMIN_SENHA');
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

if (isset($_GET['sair'])) {
    session_destroy();
    header('Location: admin.php');
    exit;
}

$erro = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($usuario !== '' && $senha !== '' && hash_equals($usuario, $_POST['usuario'] ?? '') && hash_equals($senha, $_POST['senha'] ?? '')) {
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        header('Location: admin.php');
        exit;
    }
    $erro = 'Login ou senha inválidos.';
}
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin | Confraternização</title>
    <link rel="stylesheet" href="style.css?v=2026092403">
    <style>
        body{background:#2e060c;font-family:'Nunito',sans-serif;padding:1rem}
        .container{margin:2rem auto;max-width:1000px}
        table{width:100%;border-collapse:collapse;font-size:.95rem}
        th,td{padding:.5rem;border-bottom:1px solid #e6d3a3;text-align:left}
        .wrap{overflow-x:auto}
    </style>
</head>
<body>
<div class="container">
<?php if (empty($_SESSION['admin'])): ?>
    <h1>Acesso restrito</h1>
    <form method="post">
        <div class="form-group"><label for="usuario">Login</label><input id="usuario" name="usuario" required autofocus></div>
        <div class="form-group"><label for="senha">Senha</label><input id="senha" name="senha" type="password" required></div>
        <?php if ($erro): ?><p role="alert"><?= $h($erro) ?></p><?php endif; ?>
        <button class="btn-submit">Entrar</button>
    </form>
<?php else:
    try {
        $linhas = db()->query("SELECT * FROM Confraternizacao_Virada_26_27 ORDER BY id DESC")->fetchAll();
    } catch (PDOException $e) {
        $linhas = []; // tabela só existe depois da primeira inscrição
    }
    $pessoas = array_sum(array_map(fn($l) => $l['adultos'] + $l['criancas'], $linhas));
    $total = array_sum(array_column($linhas, 'valor'));
?>
    <p style="float:right"><a href="?sair=1">Sair</a></p>
    <h1>Inscrições — Confraternização</h1>
    <p><strong><?= count($linhas) ?></strong> inscrições · <strong><?= $pessoas ?></strong> pessoas (<?= array_sum(array_column($linhas, 'adultos')) ?> adultos + <?= array_sum(array_column($linhas, 'criancas')) ?> crianças) · <strong>R$ <?= number_format($total, 2, ',', '.') ?></strong> a receber</p>
    <div class="wrap"><table>
        <tr><th>Código</th><th>Nome</th><th>Telefone</th><th>Célula</th><th>Adultos</th><th>Crianças</th><th>Valor</th><th>Pagamento</th><th>Data</th></tr>
        <?php foreach ($linhas as $l): ?>
        <tr><td><?= $h($l['codigo']) ?></td><td><?= $h($l['nome']) ?></td><td><?= $h($l['telefone']) ?></td><td><?= $h($l['celula']) ?></td>
            <td><?= $l['adultos'] ?></td><td><?= $l['criancas'] ?></td><td>R$ <?= number_format($l['valor'], 2, ',', '.') ?></td><td><?= $h($l['status']) ?></td><td><?= $h(date('d/m H:i', strtotime($l['criado_em']))) ?></td></tr>
        <?php endforeach; ?>
    </table></div>
<?php endif; ?>
</div>
</body>
</html>
