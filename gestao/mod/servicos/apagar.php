<?php
declare(strict_types=1);
// #SERVICOS: desativa um serviço (POST).
if (count(get_included_files()) === 1) { header('Location: ../../index.php'); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirecionar(urlModulo('servicos', 'listar'));

$msg = '';
$erro = '';
$nova_pass_info = '';

        $id = (int)$_POST['id'];
        (new Servico($pdo, $bid))->delete($id);
        $msg = 'Serviço desativado com sucesso.';

if ($erro) flash('erro', $erro);
if ($msg) flash('sucesso', $msg);
redirecionar(urlModulo('servicos', 'listar'));
