<?php
declare(strict_types=1);

// #CODIGO: quando um código pode aparecer no ecrã em vez de ir só por email (opções no credenciais.php).
function deveDevolverCodigo(array $cred, bool $emailEnviado): bool {
    if (($cred['api_dev_devolver_codigo'] ?? false) === true) return true;
    return !$emailEnviado && ($cred['api_codigo_se_email_falhar'] ?? false) === true;
}

/** Emails de teste (example.com, .test...). Só para estes o código de recuperar a senha aparece no ecrã. */
function emailDeTeste(string $email): bool {
    return preg_match('/@(example\.(com|net|org)|[^@]+\.(test|invalid|example))$/i', $email) === 1;
}

/** O mesmo, lendo as credenciais (para a gestão, que não usa o _lib.php da API). */
function mostrarCodigoNoEcra(bool $emailEnviado): bool {
    static $cred = null;
    if ($cred === null) $cred = require __DIR__ . '/credenciais.php';
    return deveDevolverCodigo(is_array($cred) ? $cred : [], $emailEnviado);
}
