<?php
declare(strict_types=1);

// #SEGURANCA #CABECALHOS: cabeçalhos HTTP que limitam o que o browser aceita (site, gestão e API).

/** O que as páginas podem carregar. Os estilos e scripts escritos na própria página ainda precisam de 'unsafe-inline'. */
const CSP_PAGINAS = "default-src 'self'; script-src 'self' 'unsafe-inline'; "
    . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; "
    . "img-src 'self' data: https: http:; frame-src https://maps.google.com https://www.google.com; "
    . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";
/** A API só devolve JSON: nada para carregar. */
const CSP_API = "default-src 'none'; frame-ancestors 'none'";

// Sem Strict-Transport-Security: valeria para todo o servidor da UA, que é partilhado com outros grupos.
function enviarCabecalhosSeguranca(string $csp = CSP_PAGINAS): void {
    if (headers_sent()) return;
    header_remove('X-Powered-By');
    header('Content-Security-Policy: ' . $csp);
    header('X-Frame-Options: DENY');                 // o mesmo que frame-ancestors, para browsers antigos
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}
