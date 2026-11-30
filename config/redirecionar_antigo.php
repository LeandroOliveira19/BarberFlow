<?php
declare(strict_types=1);

// As páginas antigas usam isto para mandar o visitante para o endereço novo.
if (count(get_included_files()) === 1) { header('Location: ../index.php'); exit; }

function redirecionarParaModulo(string $index, string $modulo, string $acao): never {
    $extra = $_GET;
    unset($extra['m'], $extra['a']);
    header('Location: ' . $index . '?' . http_build_query(['m' => $modulo, 'a' => $acao] + $extra), true, 302);
    exit;
}
