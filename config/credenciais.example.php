<?php
// #CONFIG: exemplo; copiar para credenciais.php, que nunca vai para o GitHub.

return [
    // Base de dados da UA
    'user' => 'esan-dsg09-web',
    'pass' => '',
    // No XAMPP, descomenta:
    // 'db_host' => '127.0.0.1', 'db_user' => 'root', 'db_pass' => '',

    // ---------- Integrações (opcionais: sem chave, a funcionalidade fica desligada) ----------
    'brevo_api_key'  => '',   // envio de emails (códigos de marcação, códigos de segurança, convites)
    'apify_token'    => '',   // reviews do Google Maps no site
    'google_api_key' => '',   // pesquisa de moradas

    // Endereço público do site, usado nos links dos emails. Sem ele, os emails saem sem o botão de cancelar.
    'url_site' => '',   // ex.: 'https://www.exemplo.pt/projeto'

    // Segredo dos tokens da app. Gera com: php -r "echo bin2hex(random_bytes(32));"
    'api_segredo' => 'GERAR_COM_bin2hex(random_bytes(32))',

    // Mostrar o código no ecrã: sempre (só no PC) ou quando o email falha. Em produção, as duas a false.
    'api_dev_devolver_codigo'    => false,
    'api_codigo_se_email_falhar' => false,
];
