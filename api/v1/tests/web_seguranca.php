<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // só na linha de comandos: os testes mexem na BD

// #TESTES #2FA: funções de segurança puras (TOTP, base32…). Uso: php api/v1/tests/web_seguranca.php

$TOTAL = 0; $FALHAS = 0;
function ok(bool $c, string $t): void {
    global $TOTAL, $FALHAS;
    $TOTAL++;
    if (!$c) $FALHAS++;
    echo ($c ? 'OK      ' : 'FALHOU  ') . $t . "\n";
}

if (!is_file(__DIR__ . '/../../../config/totp.php')) {
    ok(false, 'config/totp.php existe');
} else {
    require_once __DIR__ . '/../../../config/totp.php';

    // Base32 (RFC 4648): ida e volta
    ok(base32Codificar('12345678901234567890') === 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'base32 do segredo do RFC 6238');
    ok(base32Decodificar('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ') === '12345678901234567890', 'base32 descodifica');
    ok(base32Decodificar('gezd gnbv gy3t qojq gezd gnbv gy3t qojq') === '12345678901234567890', 'base32 aceita minúsculas e espaços');
    ok(base32Decodificar('ABC1') === null, 'base32 inválido → null');
    $bytes = random_bytes(20);
    ok(base32Decodificar(base32Codificar($bytes)) === $bytes, 'base32 ida e volta com bytes aleatórios');

    // Vetores de teste do RFC 6238 (SHA1, 8 dígitos no RFC; aqui os 6 últimos)
    $seg = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
    ok(totpCodigo($seg, 59) === '287082', 'RFC 6238 T=59 → 287082');
    ok(totpCodigo($seg, 1111111109) === '081804', 'RFC 6238 T=1111111109 → 081804');
    ok(totpCodigo($seg, 1111111111) === '050471', 'RFC 6238 T=1111111111 → 050471');
    ok(totpCodigo($seg, 1234567890) === '005924', 'RFC 6238 T=1234567890 → 005924');
    ok(totpCodigo($seg, 2000000000) === '279037', 'RFC 6238 T=2000000000 → 279037');

    // Janela de ±1 período
    $t = 1700000000;
    ok(totpVerificar($seg, totpCodigo($seg, $t), $t), 'código atual aceite');
    ok(totpVerificar($seg, totpCodigo($seg, $t - 30), $t), 'código do período anterior aceite');
    ok(totpVerificar($seg, totpCodigo($seg, $t + 30), $t), 'código do período seguinte aceite');
    ok(!totpVerificar($seg, totpCodigo($seg, $t - 60), $t), 'código de 2 períodos antes recusado');
    ok(!totpVerificar($seg, '12345', $t) && !totpVerificar($seg, 'abcdef', $t) && !totpVerificar($seg, '', $t), 'código mal formado recusado');

    $novo = totpGerarSegredo();
    ok(strlen((string)base32Decodificar($novo)) === 20, 'segredo novo tem 20 bytes');
    ok($novo !== totpGerarSegredo(), 'segredos novos são diferentes');

    $uri = totpUri($seg, 'gestor+teste@example.com');
    ok(str_starts_with($uri, 'otpauth://totp/') && str_contains($uri, 'secret=' . $seg) && str_contains($uri, 'issuer=BarberFlow'), 'URI otpauth com segredo e emissor');
    ok(str_contains($uri, rawurlencode('gestor+teste@example.com')), 'URI codifica o email');
}

// Palavra-passe dos barbeiros: as funções vivem em config/senhas.php e as páginas só as chamam
$raizSenhas = __DIR__ . '/../../..';
if (!is_file("$raizSenhas/config/senhas.php")) {
    ok(false, 'config/senhas.php existe');
} else {
    require_once "$raizSenhas/config/senhas.php";
    ok(senhaValida('Barbeiro2026') && !senhaValida('curta1') && !senhaValida('soletrasaqui') && !senhaValida('12345678'), 'regra da senha: 8 caracteres com letras e números');
    ok(senhaValida('Ação2026') && senhaValida('com "aspas" 9'), 'senha com acentos e aspas aceite');
    ok(erroNovaSenha('Barbeiro2026', 'Barbeiro2026') === null, 'senha nova válida e confirmada não dá erro');
    ok(erroNovaSenha('fraca', 'fraca') === SENHA_REGRA, 'senha fraca devolve a regra');
    ok(erroNovaSenha('Barbeiro2026', 'Barbeiro2027') === 'As duas senhas não coincidem.', 'confirmação diferente é recusada');
    ok(erroNovaSenha('', '') === SENHA_REGRA, 'senha vazia é recusada');
    $h1 = hashSenhaGerada();
    ok(password_get_info($h1)['algo'] !== null && $h1 !== hashSenhaGerada(), 'senha gerada é um hash novo de cada vez');
    $paginas = ['gestao/ativar.php', 'gestao/recuperar.php', 'gestao/mod/perfil/alterar_password.php', 'gestao/mod/barbeiros/criar.php'];
    foreach ($paginas as $p) {
        $codigo = (string)@file_get_contents("$raizSenhas/$p");
        ok(!str_contains($codigo, 'password_hash(') && !str_contains($codigo, "!== \$confirmar"), "$p só chama as funções de senhas.php");
    }
}

// Certificados SSL: o PHP da UA não tem lista de autoridades (cURL errno 60), por isso o projeto leva a sua
// e todas as chamadas HTTPS externas (Apify, Brevo) têm de a usar. A verificação nunca se desliga.
$raiz = __DIR__ . '/../../..';
if (!is_file("$raiz/config/certificados.php")) {
    ok(false, 'config/certificados.php existe');
} else {
    require_once "$raiz/config/certificados.php";
    ok(is_file(CAMINHO_CERTIFICADOS) && substr_count((string)file_get_contents(CAMINHO_CERTIFICADOS), 'BEGIN CERTIFICATE') > 100,
        'a lista de certificados do projeto existe e tem as autoridades');
    $ch = curl_init('https://example.invalid');
    usarCertificados($ch);
    ok(true, 'usarCertificados aceita um pedido cURL');
}
foreach (['config/reviews.php', 'config/mailer.php', 'config/mailer_codigo.php', 'config/mailer_contas.php'] as $f) {
    $codigo = (string)@file_get_contents("$raiz/$f");
    ok(substr_count($codigo, 'curl_init(') === substr_count($codigo, 'usarCertificados('), "$f usa a lista de certificados em cada curl_init");
    ok(!preg_match('/CURLOPT_SSL_VERIFY(PEER|HOST)\s*(=>|,)\s*(false|0)/i', $codigo), "$f não desliga a verificação SSL");
}

// Endereço dos links dos emails: vem do credenciais.php (url_site), nunca do Host do pedido, que se pode falsificar
if (!is_file("$raiz/config/endereco.php")) {
    ok(false, 'config/endereco.php existe');
} else {
    require_once "$raiz/config/endereco.php";
    require_once "$raiz/config/emails_marcacao.php";
    require_once "$raiz/config/contas.php";
    ok(enderecoSite(['url_site' => 'https://rlbarber.pt/']) === 'https://rlbarber.pt', 'url_site sem a barra final');
    ok(enderecoSite(['url_site' => ' http://127.0.0.1:8080/projeto/projeto ']) === 'http://127.0.0.1:8080/projeto/projeto', 'url_site com porta e pasta');
    foreach (['', 'rlbarber.pt', 'javascript:alert(1)', 'https://', 'https://a.pt/"onclick', 'https://a.pt/?x=1', "https://a.pt/\nx", 'https://user:x@a.pt'] as $mau) {
        ok(enderecoSite(['url_site' => $mau]) === '', 'url_site recusado: ' . json_encode($mau));
    }
    ok(enderecoSite([]) === '' && enderecoSite(['url_site' => ['x']]) === '', 'sem url_site (ou com outro tipo) não há endereço');

    $_SERVER['HTTP_HOST'] = 'atacante.example';
    $_SERVER['SCRIPT_NAME'] = '/projeto/api/v1/index.php';
    $semSite = linkCancelar('rlbarber', 1, 1, []);
    $comSite = linkCancelar('rlbarber', 1, 1, ['url_site' => 'https://rlbarber.pt']);
    ok($semSite === '', 'sem url_site o email sai sem link de cancelar');
    ok(str_starts_with($comSite, 'https://rlbarber.pt/index.php?slug=rlbarber&m=cancelar'), 'Host falso não muda o link de cancelar');
    ok(linkAtivacao('abc', ['url_site' => 'https://rlbarber.pt']) === 'https://rlbarber.pt/gestao/ativar.php?t=abc', 'Host falso não muda o link do convite');
}

// O erro técnico (SQL, tabelas) vai para o log, nunca para o ecrã da gestão
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$raiz/gestao", FilesystemIterator::SKIP_DOTS)) as $f) {
    $codigo = $f->getExtension() === 'php' ? (string)file_get_contents($f->getPathname()) : '';
    if (!str_contains($codigo, 'getMessage()')) continue;
    ok(!preg_match('/(\$(erro|msg)\s*=|echo|flash\().*getMessage\(\)/', $codigo), $f->getFilename() . ' (' . basename($f->getPath()) . ') não mostra o erro técnico');
}

// Ícone de cada serviço no site (as mesmas regras da app)
if (!is_file("$raiz/config/servicos_icones.php")) {
    ok(false, 'config/servicos_icones.php existe');
} else {
    require_once "$raiz/config/servicos_icones.php";
    foreach ([
        'Corte de cabelo' => 'corte', 'Degradê' => 'corte', 'Fade clássico' => 'corte',
        'Barba' => 'barba', 'Barboterapia' => 'barba',
        'Corte + Barba' => 'corte_barba', 'Cabelo e barba' => 'corte_barba',
        'Alisamento' => 'tratamento', 'Coloração' => 'tratamento', 'Madeixas' => 'tratamento',
        'Sobrancelha' => 'outro', '' => 'outro',
    ] as $nome => $tipo) {
        ok(tipoServico($nome) === $tipo, "tipo de \"$nome\" → $tipo");
    }
    $svg = iconeServico('barba');
    ok(str_starts_with($svg, '<svg') && str_contains($svg, 'currentColor') && str_contains($svg, 'aria-hidden="true"'), 'ícone em SVG, na cor do texto e escondido dos leitores de ecrã');
    ok(iconeServico('desconhecido') === iconeServico('outro'), 'tipo desconhecido usa o ícone por omissão');
}

echo "\n$TOTAL testes, $FALHAS falhas\n";
exit($FALHAS > 0 ? 1 : 0);
