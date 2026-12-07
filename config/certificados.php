<?php
declare(strict_types=1);

// #HTTPS: lista de certificados para o cURL (o PHP da UA não traz nenhuma); a verificação continua ligada.

const CAMINHO_CERTIFICADOS = __DIR__ . '/cacert.pem';

function usarCertificados(CurlHandle $ch): void {
    if (is_file(CAMINHO_CERTIFICADOS)) {
        curl_setopt($ch, CURLOPT_CAINFO, CAMINHO_CERTIFICADOS);
    }
}
