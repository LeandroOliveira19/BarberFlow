<?php
declare(strict_types=1);
// #SENHA: muda a senha com o código enviado por email (POST).
if (count(get_included_files()) === 1) { header('Location: ../../index.php'); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirecionar(urlModulo('perfil', 'editar'));

require_once __DIR__ . '/../../../config/contas.php';

$uid       = (int)$_SESSION['utilizador_id'];
$forcado   = (($_SESSION['precisa_alterar_password'] ?? 0) == 1);
$codigo    = preg_replace('/\D/', '', (string)($_POST['codigo'] ?? ''));
$nova      = (string)($_POST['nova_password'] ?? '');
$confirmar = (string)($_POST['confirmar_password'] ?? '');

// A senha é validada antes do código, para uma senha fraca não gastar o código
$erro = erroNovaSenha($nova, $confirmar);
if ($erro === null && !validarCodigoSeguranca($pdo, $uid, 'alterar_password', $codigo)) {
    $erro = 'Código errado ou expirado. Pede um código novo.';
}
if ($erro === null) {
    definirSenha($pdo, $uid, $nova);
    $_SESSION['precisa_alterar_password'] = 0;
    $_SESSION['sessao_versao'] = (int)($_SESSION['sessao_versao'] ?? 0) + 1;   // esta sessão continua; as outras caem
    flash('sucesso', 'Password alterada com sucesso!');
    redirecionar(urlModulo('perfil', 'editar'));
}

flash('erro', $erro);
redirecionar(urlModulo('perfil', 'editar', $forcado ? ['force' => 1] : []));
