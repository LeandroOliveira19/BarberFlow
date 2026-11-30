<?php
declare(strict_types=1);

/**
 * Lista de autoridades de certificação do projeto (cacert.pem, a lista da Mozilla distribuída com o cURL).
 * O PHP do servidor da UA não tem nenhuma configurada: sem isto, todos os pedidos HTTPS para fora
 * (reviews do Apify, emails da Brevo) falham com "unable to get local issuer certificate" (cURL errno 60).
 * A verificação SSL continua ligada; só se indica onde estão os certificados em que se confia.
 */

const CAMINHO_CERTIFICADOS = __DIR__ . '/cacert.pem';

function usarCertificados(CurlHandle $ch): void {
    if (is_file(CAMINHO_CERTIFICADOS)) {
        curl_setopt($ch, CURLOPT_CAINFO, CAMINHO_CERTIFICADOS);
    }
}
