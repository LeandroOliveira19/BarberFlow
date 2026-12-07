<?php
declare(strict_types=1);

// #SESSAO: abre a sessão com o cookie protegido (HttpOnly, SameSite e Secure em HTTPS).
function iniciarSessaoSegura(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off',
    ]);
    session_start();
}
