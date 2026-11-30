<?php
declare(strict_types=1);

// Certificados para os pedidos HTTPS (o PHP da UA não traz nenhuns). A verificação continua ligada.

const CAMINHO_CERTIFICADOS = __DIR__ . '/cacert.pem';

function usarCertificados(CurlHandle $ch): void {
    if (is_file(CAMINHO_CERTIFICADOS)) {
        curl_setopt($ch, CURLOPT_CAINFO, CAMINHO_CERTIFICADOS);
    }
}
