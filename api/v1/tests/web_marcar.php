<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // só na linha de comandos: os testes mexem na BD

// #TESTES #MARCAR: no site, um cliente não pode fazer duas marcações no mesmo dia. Uso: php api/v1/tests/web_marcar.php

$BASE = 'http://127.0.0.1:8080/projeto/projeto';
$jar  = tempnam(sys_get_temp_dir(), 'cj');
$tel  = '9140001' . random_int(10, 99);

function http(string $url, ?array $post = null): string {
    global $jar;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_FOLLOWLOCATION => false]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $r = (string)curl_exec($ch);
    $GLOBALS['ULTIMO_STATUS'] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return $r;
}

/** Abre o passo 2 do formulário (para obter o CSRF) e submete uma marcação. */
function marcarNoSite(int $sv, int $bb, string $data, string $hora, string $tel, string $paraNome = '', string $email = 'site@example.com'): array {
    global $BASE;
    $pagina = http("$BASE/index.php?m=marcar&slug=rlbarber&servico=$sv&barbeiro=$bb&data=$data");
    preg_match('/name="csrf" value="([0-9a-f]+)"/', $pagina, $m);
    $html = http("$BASE/index.php?m=marcar&slug=rlbarber", [
        'csrf' => $m[1] ?? '', 'slug' => 'rlbarber', 'servico' => $sv, 'barbeiro' => $bb, 'data' => $data, 'hora' => $hora,
        'nome' => 'Teste Site', 'telemovel' => $tel, 'email' => $email, 'para_nome' => $paraNome,
    ]);
    return [$GLOBALS['ULTIMO_STATUS'], $html];
}

// Escolhe um dia com pelo menos 2 horários livres afastados (API local)
$api = "$BASE/api/v1/index.php";
$sv = 5; $bb = 2; $data = null; $horas = [];
for ($d = 1; $d <= 14 && !$data; $d++) {
    $dia = (new DateTime('today'))->modify("+$d days")->format('Y-m-d');
    $j = json_decode(http("$api?r=barbearias/rlbarber/disponibilidade&servico_id=$sv&barbeiro_id=$bb&data=$dia"), true);
    $s = $j['slots'] ?? [];
    if (count($s) >= 10) { $data = $dia; $horas = [$s[0], $s[count($s) - 1]]; }
}

$falhas = 0;
$ok = function (bool $c, string $t) use (&$falhas) { echo ($c ? "OK      " : "FALHOU  ") . "$t\n"; if (!$c) $falhas++; };

try {
    $ok($data !== null, 'há um dia com horários livres');
    [$st1] = marcarNoSite($sv, $bb, (string)$data, $horas[0], $tel);
    $ok($st1 === 302, '1.ª marcação no site redireciona para verificar.php');

    // Reenviar o código também conta para o limite de pedidos por email
    require_once __DIR__ . '/../../../config/db.php';
    require_once __DIR__ . '/../../../config/limites.php';
    for ($i = 0; $i < 8; $i++) limitePedidosCodigo($pdo, 'site@example.com', '203.0.113.9');
    preg_match('/name="csrf" value="([0-9a-f]+)"/', http("$BASE/index.php?m=verificar&slug=rlbarber"), $mc);
    $htmlR = http("$BASE/index.php?m=verificar&slug=rlbarber", ['csrf' => $mc[1] ?? '', 'acao' => 'reenviar']);
    $ok(str_contains($htmlR, 'Demasiados pedidos'), 'reenviar no site acima do limite é recusado');
    $pdo->exec("DELETE FROM tentativas_login WHERE email LIKE 'marcar:%'");

    @unlink($jar); $jar = tempnam(sys_get_temp_dir(), 'cj');   // sessão nova, como outro separador
    [$st2, $html2] = marcarNoSite($sv, $bb, (string)$data, $horas[1], $tel);
    $ok($st2 === 200 && str_contains($html2, 'Já tens uma marcação para este dia'), '2.ª marcação no mesmo dia é recusada com a mensagem');

    // O pai marca para o filho no mesmo dia, com o mesmo telemóvel → aceite e guardado em para_nome
    @unlink($jar); $jar = tempnam(sys_get_temp_dir(), 'cj');
    [$st3] = marcarNoSite($sv, $bb, (string)$data, $horas[1], $tel, 'Tiago', 'novo@example.com');
    $ok($st3 === 302, 'marcação para outra pessoa no mesmo dia é aceite');
    require_once __DIR__ . '/../../../config/db.php';
    $q = $pdo->prepare("SELECT COUNT(*) FROM marcacoes m JOIN clientes c ON c.id = m.cliente_id WHERE c.telemovel = ? AND m.para_nome = 'Tiago'");
    $q->execute([$tel]);
    $ok((int)$q->fetchColumn() === 1, 'para_nome guardado na marcação');

    // O telemóvel já existe com outro email: os emails desta marcação vão para o que foi escrito agora
    require_once __DIR__ . '/../../../config/reservas.php';
    require_once __DIR__ . '/../../../config/emails_marcacao.php';
    $q = $pdo->prepare("SELECT m.id, m.para_nome, c.email FROM marcacoes m JOIN clientes c ON c.id = m.cliente_id WHERE c.telemovel = ? ORDER BY m.id");
    $q->execute([$tel]);
    [$antiga, $nova] = $q->fetchAll(PDO::FETCH_ASSOC);
    $ok(dadosEmailMarcacao($pdo, (int)$nova['id'])['email'] === 'novo@example.com', 'confirmação e lembrete vão para o email desta marcação');
    $ok(carregarMarcacaoPorId($pdo, (int)$nova['id'])['email'] === 'novo@example.com', 'reenviar pela API usa o email desta marcação');
    $ok(dadosEmailMarcacao($pdo, (int)$antiga['id'])['email'] === 'site@example.com', 'a marcação anterior mantém o email dela');
    $ok($nova['email'] === 'site@example.com', 'o email guardado na ficha do cliente não muda');
    preg_match('/name="csrf" value="([0-9a-f]+)"/', http("$BASE/index.php?m=verificar&slug=rlbarber"), $mc);
    http("$BASE/index.php?m=verificar&slug=rlbarber", ['csrf' => $mc[1] ?? '', 'acao' => 'reenviar']);
    $q = $pdo->prepare("SELECT GROUP_CONCAT(destino ORDER BY id) FROM verificacoes WHERE marcacao_id = ?");
    $q->execute([(int)$nova['id']]);
    $ok($q->fetchColumn() === 'novo@example.com,novo@example.com', 'reenviar no site usa o email desta marcação');
    $pdo->prepare("DELETE FROM verificacoes WHERE marcacao_id = ?")->execute([(int)$antiga['id']]);
    $ok(dadosEmailMarcacao($pdo, (int)$antiga['id'])['email'] === 'site@example.com', 'sem registo do código, usa o email da ficha do cliente');
    $pagina = http("$BASE/index.php?m=marcar&slug=rlbarber&servico=$sv&barbeiro=$bb&data=$data");
    $ok(str_contains($pagina, 'name="para_nome"'), 'formulário tem o campo "Para quem é a marcação?"');

    // Token CSRF errado (sessão expirada / outro separador): nada é gravado e o formulário volta com os dados
    @unlink($jar); $jar = tempnam(sys_get_temp_dir(), 'cj');
    http("$BASE/index.php?m=marcar&slug=rlbarber");
    $html5 = http("$BASE/index.php?m=marcar&slug=rlbarber", [
        'csrf' => 'token-antigo', 'servico' => $sv, 'barbeiro' => $bb, 'data' => $data, 'hora' => $horas[0],
        'nome' => 'Cliente Token Velho', 'telemovel' => $tel, 'email' => 'site@example.com',
    ]);
    $ok($GLOBALS['ULTIMO_STATUS'] === 200 && str_contains($html5, 'A sessão expirou') && str_contains($html5, 'value="Cliente Token Velho"'),
        'CSRF errado mostra "A sessão expirou" e mantém o nome escrito');
    $q = $pdo->prepare("SELECT COUNT(*) FROM marcacoes m JOIN clientes c ON c.id = m.cliente_id WHERE c.telemovel = ?");
    $q->execute([$tel]);
    $ok((int)$q->fetchColumn() === 2, 'CSRF errado não cria marcação');

    // Demasiados pedidos com o mesmo email: o site também recusa e mostra a mensagem
    $pdo->exec("DELETE FROM tentativas_login WHERE email LIKE 'marcar:%'");
    for ($i = 0; $i < 8; $i++) marcarNoSite($sv, $bb, (string)$data, $horas[0], $tel);   // horário ocupado: conta e não cria
    [$st6, $html6] = marcarNoSite($sv, $bb, (string)$data, $horas[0], $tel);
    $ok($st6 === 200 && str_contains($html6, 'Demasiados pedidos'), '9.º pedido com o mesmo email é recusado no site');
} finally {
    require_once __DIR__ . '/../../../config/db.php';
    $pdo->exec("DELETE FROM tentativas_login WHERE email LIKE 'marcar:%'");
    $pdo->prepare("DELETE v FROM verificacoes v JOIN marcacoes m ON m.id = v.marcacao_id JOIN clientes c ON c.id = m.cliente_id WHERE c.barbearia_id = 1 AND c.telemovel = ?")->execute([$tel]);
    $pdo->prepare("DELETE m FROM marcacoes m JOIN clientes c ON c.id = m.cliente_id WHERE c.barbearia_id = 1 AND c.telemovel = ?")->execute([$tel]);
    $pdo->prepare("DELETE FROM clientes WHERE barbearia_id = 1 AND telemovel = ?")->execute([$tel]);
    @unlink($jar);
}
echo "\n$falhas falhas\n";
exit($falhas > 0 ? 1 : 0);
