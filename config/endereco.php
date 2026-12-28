<?php
declare(strict_types=1);

// #CONFIG #SEGURANCA: endereço público do site para os links dos emails ('url_site' no credenciais.php).
// O Host do pedido não serve: quem faz o pedido escolhe-o, e o link apontaria para outro site.

/** Endereço do site sem a barra final; '' se 'url_site' faltar ou não for um endereço http(s) simples. */
function enderecoSite(?array $cred = null): string {
    $cred ??= require __DIR__ . '/credenciais.php';
    $url = $cred['url_site'] ?? '';
    if (!is_string($url)) return '';
    $url = rtrim(trim($url), '/');
    return preg_match('#^https?://[a-z0-9.-]+(:\d{1,5})?(/[a-z0-9._~-]+)*$#iD', $url) === 1 ? $url : '';
}
