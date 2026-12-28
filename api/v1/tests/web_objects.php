<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // só na linha de comandos: os testes mexem na BD

// #TESTES #BD: CRUD das classes de objects/ e isolamento entre barbearias. Uso: php api/v1/tests/web_objects.php

require_once __DIR__ . '/../../../config/db.php';
$O = __DIR__ . '/../../../objects/';
$FALHAS = 0; $TOTAL = 0;
function ok(bool $c, string $t): void {
    global $FALHAS, $TOTAL; $TOTAL++;
    echo ($c ? 'OK      ' : 'FALHOU  ') . "$t\n";
    if (!$c) $FALHAS++;
}

foreach (['Servico', 'Fornecedor', 'Bancada', 'Configuracao'] as $c) {
    ok(is_file("$O$c.php"), "objects/$c.php existe");
    if (is_file("$O$c.php")) require_once "$O$c.php";
}
if ($FALHAS > 0) { echo "\n$TOTAL testes, $FALHAS falhas\n"; exit(1); }

$criados = ['servicos' => [], 'fornecedores' => [], 'bancadas' => []];
try {
    /* ---------- Servico ---------- */
    $s = new Servico($pdo, 1);
    $id = $s->create(['nome' => 'Objeto Teste', 'duracao_minutos' => 25, 'preco' => 8.5, 'descricao' => 'x']);
    $criados['servicos'][] = $id;
    $um = $s->readOne($id);
    ok($id > 0 && $um !== null && $um['nome'] === 'Objeto Teste' && (int)$um['duracao_minutos'] === 25, 'Servico: create + readOne');
    ok($s->update($id, ['nome' => 'Objeto Teste 2', 'duracao_minutos' => 30, 'preco' => 9, 'descricao' => '']), 'Servico: update');
    ok(in_array('Objeto Teste 2', array_column($s->read(), 'nome'), true), 'Servico: read (ativos) contém o atualizado');
    ok((new Servico($pdo, 2))->readOne($id) === null, 'Servico: isolado por barbearia (outra barbearia não vê)');
    ok(!(new Servico($pdo, 2))->delete($id), 'Servico: outra barbearia não consegue desativar');
    ok($s->delete($id) && !in_array($id, array_column($s->read(), 'id')), 'Servico: delete desativa (sai da lista)');

    /* ---------- Fornecedor ---------- */
    $f = new Fornecedor($pdo, 1);
    $fid = $f->create(['nome' => 'Fornecedor Objeto', 'contacto' => 'Ana', 'telefone' => '', 'email' => '', 'nif' => '']);
    $criados['fornecedores'][] = $fid;
    ok($f->readOne($fid)['contacto'] === 'Ana', 'Fornecedor: create + readOne');
    ok($f->update($fid, ['nome' => 'Fornecedor Objeto', 'contacto' => 'Rui', 'telefone' => '', 'email' => '', 'nif' => '']) && $f->readOne($fid)['contacto'] === 'Rui', 'Fornecedor: update');
    ok((new Fornecedor($pdo, 2))->readOne($fid) === null, 'Fornecedor: isolado por barbearia');

    /* ---------- Bancada ---------- */
    $b = new Bancada($pdo, 1);
    $bid = $b->create('', null);
    $criados['bancadas'][] = $bid;
    ok(str_starts_with((string)$b->readOne($bid)['nome'], 'Bancada '), 'Bancada: nome automático quando vazio');
    ok($b->setAtiva($bid, false) && (int)$b->readOne($bid)['ativo'] === 0, 'Bancada: desativar');
    ok($b->setAtiva($bid, true) && (int)$b->readOne($bid)['ativo'] === 1, 'Bancada: reativar');
    ok(in_array($bid, array_map('intval', array_column($b->read(), 'id')), true), 'Bancada: read inclui a nova');

    /* ---------- Configuracao ---------- */
    $cfg = new Configuracao($pdo, 1);
    $antes = $cfg->read();
    ok(isset($antes['tema_layout']), 'Configuracao: read devolve chave => valor');
    $cfg->save(['slogan' => 'Slogan Objeto']);
    ok($cfg->read()['slogan'] === 'Slogan Objeto', 'Configuracao: save');
    $cfg->save(['slogan' => (string)($antes['slogan'] ?? '')]);

    /* ---------- Reviews do Google: cache na BD (o servidor da UA não deixa o PHP escrever ficheiros) ---------- */
    require_once __DIR__ . '/../../../config/reviews.php';
    $guardarCache = $pdo->prepare("SELECT barbearia_id, chave, valor FROM configuracoes WHERE barbearia_id IN (1, 2) AND chave LIKE 'cache\\_reviews%'");
    $guardarCache->execute();
    $cacheOriginal = $guardarCache->fetchAll(PDO::FETCH_ASSOC);
    $limparCache = fn() => $pdo->exec("DELETE FROM configuracoes WHERE barbearia_id IN (1, 2) AND chave LIKE 'cache\\_reviews%'");
    try {
        $limparCache();
        $pedidos = 0;
        $falsas = [['author_name' => 'Ana "Zé" Íris', 'rating' => 5, 'text' => 'Ótimo & rápido']];
        $bom   = function () use (&$pedidos, $falsas) { $pedidos++; return $falsas; };
        $falha = function () use (&$pedidos) { $pedidos++; return null; };
        $t = 1_800_000_000;

        ok(reviewsDecidir(false, 0, 0, $t) === 'pedir', 'Reviews: sem cache → pedir');
        ok(reviewsDecidir(true, $t - 3600, 0, $t) === 'cache', 'Reviews: cache com 1 h → usar a cache');
        ok(reviewsDecidir(true, $t - 90000, 0, $t) === 'pedir', 'Reviews: cache com mais de 24 h → pedir');
        ok(reviewsDecidir(true, $t - 90000, $t - 600, $t) === 'cache', 'Reviews: falhou há 10 min → não volta a pedir');

        ok(obterReviewsApify($pdo, 'PLACE1', 'tok', 1, $bom, $t) === $falsas && $pedidos === 1, 'Reviews: primeiro pedido vai ao Apify');
        ok(obterReviewsApify($pdo, 'PLACE1', 'tok', 1, $bom, $t + 60) === $falsas && $pedidos === 1, 'Reviews: segunda visita vem da BD (sem pedir)');
        ok((new Configuracao($pdo, 1))->read()['cache_reviews_place'] === 'PLACE1', 'Reviews: a cache guarda o Place ID');

        ok(obterReviewsApify($pdo, 'PLACE1', 'tok', 1, $falha, $t + 90000) === $falsas && $pedidos === 2, 'Reviews: cache antiga + Apify falha → mostra as antigas');
        ok(obterReviewsApify($pdo, 'PLACE1', 'tok', 1, $bom, $t + 90060) === $falsas && $pedidos === 2, 'Reviews: logo a seguir a uma falha não volta a pedir');
        ok(obterReviewsApify($pdo, 'PLACE1', 'tok', 1, $bom, $t + 90000 + 1801) === $falsas && $pedidos === 3, 'Reviews: 30 min depois da falha volta a pedir');

        ok(obterReviewsApify($pdo, 'PLACE2', 'tok', 1, $bom, $t + 90000 + 1900) === $falsas && $pedidos === 4, 'Reviews: Place ID mudou → pede de novo');

        ok(obterReviewsApify($pdo, 'PLACE9', 'tok', 2, $falha, $t) === [] && $pedidos === 5, 'Reviews: outra barbearia não vê a cache da primeira');
        ok(obterReviewsApify($pdo, 'PLACE9', 'tok', 2, $bom, $t + 60) === [] && $pedidos === 5, 'Reviews: sem cache e falha recente → lista vazia, sem pedir');

        $muitas = array_fill(0, 400, ['author_name' => 'X', 'rating' => 4, 'text' => str_repeat('á', 300)]);
        $grandes = function () use ($muitas) { return $muitas; };
        $r = obterReviewsApify($pdo, 'PLACE3', 'tok', 1, $grandes, $t + 200000);
        ok(count($r) < 400 && strlen((new Configuracao($pdo, 1))->read()['cache_reviews']) <= 60000, 'Reviews: cache cortada para caber no campo TEXT');
    } finally {
        $limparCache();
        $repor = $pdo->prepare("INSERT INTO configuracoes (barbearia_id, chave, valor) VALUES (?, ?, ?)");
        foreach ($cacheOriginal as $l) $repor->execute([$l['barbearia_id'], $l['chave'], $l['valor']]);
    }

    /* ---------- Emails das marcações: texto do email e lembrete do dia anterior ---------- */
    require_once __DIR__ . '/../../../config/emails_marcacao.php';
    $html = htmlEmailMarcacao(
        ['barbearia' => 'Barbearia "A&B"', 'servico' => 'Corte <b>', 'barbeiro' => 'Zé', 'inicio' => '2026-12-03 15:00:00', 'morada' => 'Rua 1', 'telefone' => '917095708'],
        'Marcação confirmada', 'Esperamos por ti.', 'https://exemplo.pt/index.php?m=cancelar&id=1&t=abc'
    );
    ok(str_contains($html, 'Barbearia &quot;A&amp;B&quot;') && str_contains($html, 'Corte &lt;b&gt;') && !str_contains($html, '<b>'), 'Email: nomes escapados');
    ok(str_contains($html, '03/12/2026') && str_contains($html, '15:00') && str_contains($html, 'm=cancelar&amp;id=1&amp;t=abc'), 'Email: data, hora e link para cancelar');
    ok(!str_contains(htmlEmailMarcacao(['barbearia' => 'B', 'servico' => 'S', 'barbeiro' => 'X', 'inicio' => '2026-12-03 15:00:00', 'morada' => '', 'telefone' => ''], 'T', 'I', ''), 'Cancelar'), 'Email: sem link não mostra "Cancelar"');

    // Aviso ao barbeiro quando o cliente cancela
    $aviso = emailAvisoCancelamento(['barbearia' => 'RL', 'servico' => 'Corte', 'barbeiro' => 'Leo', 'barbeiro_email' => 'leo@rl.pt',
        'inicio' => '2026-12-03 12:15:00', 'cliente' => 'Ana "Zé" <Íris>', 'telemovel' => '912345678', 'para_nome' => 'Tiago']);
    ok($aviso['para'] === 'leo@rl.pt' && str_contains($aviso['assunto'], '03/12') && str_contains($aviso['assunto'], '12:15'), 'Aviso: vai para o barbeiro, com o dia e a hora no assunto');
    ok(str_contains($aviso['html'], 'Ana &quot;Zé&quot; &lt;Íris&gt;') && str_contains($aviso['html'], '912345678') && str_contains($aviso['html'], 'Tiago') && str_contains($aviso['html'], 'livre'),
        'Aviso: cliente escapado, telemóvel, para quem era e "horário livre"');
    $semPara = emailAvisoCancelamento(['barbearia' => 'RL', 'servico' => 'Corte', 'barbeiro' => 'Leo', 'barbeiro_email' => '', 'inicio' => '2026-12-03 12:15:00', 'cliente' => 'Ana', 'telemovel' => '', 'para_nome' => null]);
    ok($semPara['para'] === '' && !str_contains($semPara['html'], 'Para:'), 'Aviso: sem "para quem" não mostra essa linha');

    $id1 = (int)$pdo->query("SELECT id FROM utilizadores WHERE barbearia_id = 1 AND ativo = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $sv1 = (int)$pdo->query("SELECT id FROM servicos WHERE barbearia_id = 1 ORDER BY id LIMIT 1")->fetchColumn();
    $id2u = (int)($pdo->query("SELECT id FROM utilizadores WHERE barbearia_id = 2 ORDER BY id LIMIT 1")->fetchColumn() ?: $id1);
    $sv2 = (int)($pdo->query("SELECT id FROM servicos WHERE barbearia_id = 2 ORDER BY id LIMIT 1")->fetchColumn() ?: $sv1);
    $pdo->exec("INSERT INTO clientes (barbearia_id, nome, telemovel, email) VALUES (1, 'Cliente Lembrete', '919990077', 'lembrete@example.com')");
    $cliL = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO clientes (barbearia_id, nome, telemovel, email) VALUES (2, 'Cliente Lembrete', '919990077', 'lembrete@example.com')");
    $cliL2 = (int)$pdo->lastInsertId();
    $agora = '2030-06-10 12:00:00';
    $nova = function (int $bid, int $cli, int $barb, int $sv, string $inicio, string $estado = 'confirmada', string $verificado = '2030-06-09 10:00:00', ?string $lembrete = null) use ($pdo): int {
        $pdo->prepare("INSERT INTO marcacoes (barbearia_id, cliente_id, barbeiro_id, servico_id, inicio, fim, estado, verificado_em, lembrete_email_em)
                       VALUES (?, ?, ?, ?, ?, ? + INTERVAL 30 MINUTE, ?, ?, ?)")
            ->execute([$bid, $cli, $barb, $sv, $inicio, $inicio, $estado, $verificado, $lembrete]);
        return (int)$pdo->lastInsertId();
    };
    try {
        $pdo->exec("DELETE FROM configuracoes WHERE barbearia_id IN (1, 2) AND chave = 'lembretes_verificados_em'");
        $amanha   = $nova(1, $cliL, $id1, $sv1, '2030-06-11 10:00:00');
        $longe    = $nova(1, $cliL, $id1, $sv1, '2030-06-12 10:00:00');
        $jaJa     = $nova(1, $cliL, $id1, $sv1, '2030-06-10 12:30:00');
        $cancel   = $nova(1, $cliL, $id1, $sv1, '2030-06-11 11:00:00', 'cancelada');
        $enviado  = $nova(1, $cliL, $id1, $sv1, '2030-06-11 12:00:00', 'confirmada', '2030-06-09 10:00:00', '2030-06-10 09:00:00');
        $acabada  = $nova(1, $cliL, $id1, $sv1, '2030-06-11 13:00:00', 'confirmada', '2030-06-10 11:30:00');
        $outra    = $nova(2, $cliL2, $id2u, $sv2, '2030-06-11 10:00:00');

        ok(lembretesPorEnviar($pdo, 1, $agora) === [$amanha], 'Lembrete: só a confirmada de amanhã (não as longe, já a seguir, canceladas, já lembradas ou acabadas de confirmar)');
        ok(lembretesPorEnviar($pdo, 2, $agora) === [$outra], 'Lembrete: cada barbearia só vê as suas');

        $enviadas = [];
        $falso = function (int $id) use (&$enviadas): bool { $enviadas[] = $id; return true; };
        ok(enviarLembretes($pdo, 1, $agora, $falso) === 1 && $enviadas === [$amanha], 'Lembrete: envia a de amanhã');
        $st = $pdo->prepare("SELECT lembrete_email_em FROM marcacoes WHERE id = ?"); $st->execute([$amanha]);
        ok($st->fetchColumn() !== null, 'Lembrete: fica marcado como enviado');
        $pdo->exec("UPDATE marcacoes SET lembrete_email_em = NULL WHERE id = $amanha");
        ok(enviarLembretes($pdo, 1, '2030-06-10 12:05:00', $falso) === 0, 'Lembrete: não volta a verificar antes de 10 min');

        $falha = fn(int $id): bool => false;
        ok(enviarLembretes($pdo, 1, '2030-06-10 12:20:00', $falha) === 0, 'Lembrete: email falhou → 0 enviados');
        $st->execute([$amanha]);
        ok($st->fetchColumn() === null, 'Lembrete: se o email falhar, tenta outra vez mais tarde');

        $d = dadosEmailMarcacao($pdo, $amanha);
        $emailBarb = (string)$pdo->query("SELECT email FROM utilizadores WHERE id = $id1")->fetchColumn();
        ok($d !== null && $d['barbeiro_email'] === $emailBarb && $d['cliente'] === 'Cliente Lembrete' && $d['telemovel'] === '919990077', 'Aviso: os dados da marcação trazem o email do barbeiro e o cliente');
    } finally {
        $pdo->exec("DELETE FROM marcacoes WHERE cliente_id IN ($cliL, $cliL2)");
        $pdo->exec("DELETE FROM clientes WHERE id IN ($cliL, $cliL2)");
        $pdo->exec("DELETE FROM configuracoes WHERE barbearia_id IN (1, 2) AND chave = 'lembretes_verificados_em'");
    }
} finally {
    foreach ($criados['servicos'] as $id) $pdo->exec("DELETE FROM servicos WHERE id = " . (int)$id);
    foreach ($criados['fornecedores'] as $id) $pdo->exec("DELETE FROM fornecedores WHERE id = " . (int)$id);
    foreach ($criados['bancadas'] as $id) $pdo->exec("DELETE FROM bancadas WHERE id = " . (int)$id);
}
echo "\n$TOTAL testes, $FALHAS falhas\n";
exit($FALHAS > 0 ? 1 : 0);
