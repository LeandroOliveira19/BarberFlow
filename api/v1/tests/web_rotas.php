<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // só na linha de comandos: os testes mexem na BD

// #TESTES #PERMISSOES #CSRF: rotas da gestão e do site, perfis e CSRF. Uso: php api/v1/tests/web_rotas.php

require __DIR__ . '/_sessao.php';
require_once __DIR__ . '/../../../config/db.php';

$BASE = 'http://127.0.0.1:8080/projeto/projeto/';
$FALHAS = 0; $TOTAL = 0;

function ok(bool $c, string $t, ?array $r = null): void {
    global $FALHAS, $TOTAL;
    $TOTAL++;
    if ($c) { echo "OK      $t\n"; return; }
    $FALHAS++;
    $extra = $r ? "  [{$r['status']}" . ($r['local'] ? " -> {$r['local']}" : '') . '] ' . substr(strip_tags($r['html']), 0, 160) : '';
    echo "FALHOU  $t$extra\n";
}

/* ===================== Task 1: helpers ===================== */
function teste_modular_helpers(): void {
    $ficheiro = __DIR__ . '/../../../config/modular.php';
    ok(is_file($ficheiro), 'config/modular.php existe');
    if (!is_file($ficheiro)) return;
    require_once $ficheiro;
    $_GET = ['m' => '../x', 'a' => 'Agenda', 'b' => ''];
    ok(lerParametro('m', 'dashboard') === 'dashboard', 'lerParametro recusa ../');
    ok(lerParametro('a', 'ver') === 'ver', 'lerParametro recusa maiúsculas');
    ok(lerParametro('b', 'ver') === 'ver', 'lerParametro: vazio → omissão');
    ok(lerParametro('nao_existe', 'ver') === 'ver', 'lerParametro: ausente → omissão');
    $_GET = ['m' => 'agenda'];
    ok(lerParametro('m', 'dashboard') === 'agenda', 'lerParametro aceita [a-z_]');
    $p = ['agenda' => ['listar', 'estado']];
    ok(validarModulo('agenda', 'listar', $p), 'validarModulo: ação permitida');
    ok(!validarModulo('agenda', 'apagar', $p), 'validarModulo: ação não permitida');
    ok(!validarModulo('x', 'y', $p), 'validarModulo: módulo inexistente');
    ok(urlModulo('servicos', 'listar', ['id' => 3]) === 'index.php?m=servicos&a=listar&id=3', 'urlModulo');
}

/* ===================== Task 2: gestao/index.php ===================== */
function teste_gestao_base(): void {
    global $BASE;
    $anon = new Sessao($BASE);
    $r = $anon->get('gestao/index.php?m=agenda&a=listar');
    ok($r['status'] === 302 && str_contains($r['local'], 'login.php'), 'anónimo → login.php', $r);

    $g = new Sessao($BASE);
    ok($g->login(TESTE_GESTOR), 'login do gestor de teste');
    $r = $g->get('gestao/index.php');
    ok($r['status'] === 200 && str_contains($r['html'], 'Dashboard') && semErrosPhp($r['html']), 'gestor: dashboard 200 sem erros PHP', $r);
    ok(str_contains($r['html'], 'class="sidebar"') && str_contains($r['html'], '</html>'), 'estrutura (menu + fecho) desenhada pelo index', $r);
    ok(substr_count($r['html'], '<html') === 1, 'só um <html> (o módulo não desenha a estrutura)', $r);

    // parâmetros maliciosos nunca incluem fora de mod/
    foreach (['?m=../../config&a=db', '?m=dashboard&a=../../../config/db', '?m%5B%5D=x', '?m=DASHBOARD&a=ver', '?m=nao_existe&a=ver'] as $q) {
        $r = $g->get('gestao/index.php' . $q);
        ok($r['status'] === 200 && str_contains($r['html'], 'Dashboard') && semErrosPhp($r['html']), "parâmetros inválidos $q → dashboard", $r);
    }
    $r = $g->get('gestao/index.php?m=nao_existe&a=ver');
    ok(str_contains($r['html'], 'Página não encontrada'), 'módulo inválido mostra aviso', $r);

    // Acesso direto aos ficheiros incluídos
    foreach (['gestao/mod/dashboard/ver.php', 'gestao/layout/cabecalho.php', 'gestao/layout/menu.php', 'gestao/layout/rodape.php'] as $f) {
        $r = $anon->get($f);
        ok($r['status'] === 302 && str_contains($r['local'], 'index.php'), "acesso direto bloqueado: $f", $r);
    }
}

/* ===================== Task 3: agenda e perfil ===================== */
$GLOBALS['LIMPEZA'] = [];

/** Marcação de teste (amanhã 10:00) para o barbeiro de teste. Devolve o id. */
function criarMarcacaoTeste(PDO $pdo, string $estado = 'confirmada'): int {
    $barb = (int)$pdo->query("SELECT id FROM utilizadores WHERE email = '" . TESTE_BARBEIRO . "'")->fetchColumn();
    $pdo->prepare("INSERT INTO clientes (barbearia_id, nome, telemovel, email) VALUES (1, 'Cliente Rotas', '919990001', 'rotas@example.com')
                   ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)")->execute();
    $cli = (int)$pdo->lastInsertId();
    $sv  = (int)$pdo->query("SELECT id FROM servicos WHERE barbearia_id = 1 AND ativo = 1 LIMIT 1")->fetchColumn();
    $ini = (new DateTime('tomorrow'))->setTime(10, 0);
    $pdo->prepare("INSERT INTO marcacoes (barbearia_id, cliente_id, barbeiro_id, servico_id, inicio, fim, estado) VALUES (1, ?, ?, ?, ?, ?, ?)")
        ->execute([$cli, $barb, $sv, $ini->format('Y-m-d H:i:s'), (clone $ini)->modify('+30 minutes')->format('Y-m-d H:i:s'), $estado]);
    return (int)$pdo->lastInsertId();
}

function estadoMarcacao(PDO $pdo, int $id): string {
    $st = $pdo->prepare("SELECT estado FROM marcacoes WHERE id = ?");
    $st->execute([$id]);
    return (string)$st->fetchColumn();
}

function limparDadosTeste(PDO $pdo): void {
    $pdo->exec("DELETE m FROM marcacoes m JOIN clientes c ON c.id = m.cliente_id WHERE c.telemovel = '919990001'");
    $pdo->exec("DELETE FROM clientes WHERE telemovel = '919990001'");
    foreach ($GLOBALS['LIMPEZA'] as $sql) $pdo->exec($sql);
}

function teste_agenda_perfil(): void {
    global $BASE, $pdo;
    $g = new Sessao($BASE); $g->login(TESTE_GESTOR);
    $b = new Sessao($BASE); $b->login(TESTE_BARBEIRO);
    $dia = (new DateTime('tomorrow'))->format('Y-m-d');

    foreach (['gestor' => $g, 'barbeiro' => $b] as $quem => $s) {
        $r = $s->get('gestao/index.php?m=agenda&a=listar');
        ok($r['status'] === 200 && str_contains($r['html'], 'Agenda') && semErrosPhp($r['html']), "$quem: agenda/listar 200", $r);
        ok(stripos(ltrim($r['html']), '<!DOCTYPE html>') === 0, "$quem: página da gestão começa com <!DOCTYPE html>", $r);
        $r = $s->get('gestao/index.php?m=perfil&a=editar');
        ok($r['status'] === 200 && str_contains($r['html'], 'O Meu Perfil') && semErrosPhp($r['html']), "$quem: perfil/editar 200", $r);
    }

    $id = criarMarcacaoTeste($pdo);
    $r = $g->get("gestao/index.php?m=agenda&a=listar&data=$dia");
    ok(str_contains($r['html'], 'Cliente Rotas'), 'marcação de teste aparece na agenda do dia', $r);
    $csrf = Sessao::csrf($r['html']);
    $r = $g->post('gestao/index.php?m=agenda&a=estado', ['id' => $id, 'estado' => 'concluida']);
    ok(estadoMarcacao($pdo, $id) === 'confirmada', 'POST sem CSRF não muda o estado', $r);
    $r = $g->post("gestao/index.php?m=agenda&a=estado&data=$dia", ['id' => $id, 'estado' => 'concluida', 'csrf' => $csrf]);
    ok(estadoMarcacao($pdo, $id) === 'concluida', 'POST com CSRF muda o estado', $r);
    ok($r['status'] === 302 && str_contains($r['local'], 'm=agenda') && str_contains($r['local'], 'a=listar') && str_contains($r['local'], "data=$dia"),
       'depois do POST volta à agenda com os mesmos filtros', $r);
    $r = $g->get('gestao/index.php?m=agenda&a=estado');
    ok($r['status'] === 302 && str_contains($r['local'], 'a=listar'), 'GET a uma ação de escrita volta à listagem', $r);

    $r = $g->get('gestao/agenda.php?vista=semana');
    ok($r['status'] === 302 && str_contains($r['local'], 'index.php?m=agenda&a=listar') && str_contains($r['local'], 'vista=semana'), 'agenda.php antigo redireciona', $r);
    $r = $g->get('gestao/perfil.php?force=1');
    ok($r['status'] === 302 && str_contains($r['local'], 'm=perfil') && str_contains($r['local'], 'force=1'), 'perfil.php antigo redireciona', $r);

    // obrigação de alterar a password não se contorna com ?m=
    $pdo->exec("UPDATE utilizadores SET precisa_alterar_password = 1 WHERE email = '" . TESTE_BARBEIRO . "'");
    $f = new Sessao($BASE); $f->login(TESTE_BARBEIRO);
    $r = $f->get('gestao/index.php?m=agenda&a=listar');
    ok($r['status'] === 302 && str_contains($r['local'], 'm=perfil') && str_contains($r['local'], 'force=1'), 'com password por alterar, agenda → perfil', $r);
    $r = $f->get('gestao/index.php?m=perfil&a=xyz');
    ok($r['status'] === 302 && str_contains($r['local'], 'm=perfil') && str_contains($r['local'], 'force=1'), 'com password por alterar, perfil/ação inválida → perfil (não o dashboard)', $r);
    $r = $f->get('gestao/index.php?m=perfil&a=editar&force=1');
    ok($r['status'] === 200 && str_contains($r['html'], 'Obrigatório'), 'perfil mostra a alteração obrigatória', $r);
    // A alteração obrigatória também passa pelo código enviado por email (em modo dev aparece no ecrã)
    $codigo = pedirCodigoSenha($f, Sessao::csrf($r['html']), true);
    $r = $f->post('gestao/index.php?m=perfil&a=alterar_password', [
        'codigo' => $codigo, 'nova_password' => TESTE_PASSWORD, 'confirmar_password' => TESTE_PASSWORD, 'csrf' => Sessao::csrf($r['html'])]);
    $flag = (int)$pdo->query("SELECT precisa_alterar_password FROM utilizadores WHERE email = '" . TESTE_BARBEIRO . "'")->fetchColumn();
    ok($flag === 0, 'alterar password limpa a obrigação', $r);
    $r = $f->get('gestao/index.php?m=agenda&a=listar');
    ok($r['status'] === 200, 'depois de alterar, a agenda abre', $r);

    // Perfil: guardar o nome (POST → flash → editar)
    $r = $g->get('gestao/index.php?m=perfil&a=editar');
    $r = $g->post('gestao/index.php?m=perfil&a=guardar', ['nome' => 'Gestor Teste 2', 'csrf' => Sessao::csrf($r['html'])]);
    ok($r['status'] === 302 && str_contains($r['local'], 'a=editar'), 'perfil/guardar redireciona para editar', $r);
    $r = $g->get('gestao/index.php?m=perfil&a=editar');
    ok(str_contains($r['html'], 'Perfil atualizado com sucesso') && str_contains($r['html'], 'Gestor Teste 2'), 'mensagem de sucesso e nome novo', $r);
}

/* ===================== Task 4: módulos só de gestor ===================== */
function servicoTesteExiste(PDO $pdo, string $nome): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM servicos WHERE barbearia_id = 1 AND nome = ? AND ativo = 1");
    $st->execute([$nome]);
    return (int)$st->fetchColumn() > 0;
}

function teste_modulos_gestor(): void {
    global $BASE, $pdo;
    $GLOBALS['LIMPEZA'][] = "DELETE FROM servicos WHERE barbearia_id = 1 AND nome LIKE 'Serviço Rotas%'";
    $GLOBALS['LIMPEZA'][] = "DELETE FROM fornecedores WHERE barbearia_id = 1 AND nome = 'Fornecedor Rotas'";
    $g = new Sessao($BASE); $g->login(TESTE_GESTOR);
    $b = new Sessao($BASE); $b->login(TESTE_BARBEIRO);

    $leituras = ['servicos' => 'listar', 'barbeiros' => 'listar', 'bancadas' => 'listar', 'fornecedores' => 'listar', 'definicoes' => 'editar'];
    $titulos  = ['servicos' => 'Serviços', 'barbeiros' => 'Barbeiros', 'bancadas' => 'Bancadas', 'fornecedores' => 'Fornecedores', 'definicoes' => 'Definições'];
    foreach ($leituras as $m => $a) {
        $r = $g->get("gestao/index.php?m=$m&a=$a");
        ok($r['status'] === 200 && str_contains($r['html'], $titulos[$m]) && semErrosPhp($r['html']) && !str_contains($r['html'], 'Página não encontrada'),
           "gestor: $m/$a 200", $r);
        $r = $b->get("gestao/index.php?m=$m&a=$a");
        ok($r['status'] === 200 && str_contains($r['html'], 'Página não encontrada'), "barbeiro: $m é só de gestor", $r);
        $r = $g->get("gestao/$m.php");
        ok($r['status'] === 302 && str_contains($r['local'], "m=$m"), "$m.php antigo redireciona", $r);
    }

    // Criar → editar → apagar um serviço pela gestão (os 302 provam que não há saída antes do header)
    $r = $g->get('gestao/index.php?m=servicos&a=listar');
    $csrf = Sessao::csrf($r['html']);
    $r = $g->post('gestao/index.php?m=servicos&a=guardar', ['nome' => 'Serviço Rotas', 'duracao_minutos' => 30, 'preco' => '9,50', 'descricao' => '', 'csrf' => $csrf]);
    ok($r['status'] === 302 && str_contains($r['local'], 'a=listar') && servicoTesteExiste($pdo, 'Serviço Rotas'), 'gestor cria serviço', $r);
    $r = $g->get('gestao/index.php?m=servicos&a=listar');
    ok(str_contains($r['html'], 'Serviço adicionado com sucesso'), 'mensagem de sucesso ao criar', $r);
    $id = (int)$pdo->query("SELECT id FROM servicos WHERE barbearia_id = 1 AND nome = 'Serviço Rotas'")->fetchColumn();
    $r = $g->get("gestao/index.php?m=servicos&a=listar&editar=$id");
    ok(str_contains($r['html'], 'value="Serviço Rotas"'), 'link Editar carrega o serviço no formulário', $r);
    $r = $g->post('gestao/index.php?m=servicos&a=guardar', ['id' => $id, 'nome' => 'Serviço Rotas 2', 'duracao_minutos' => 45, 'preco' => '10', 'csrf' => $csrf]);
    ok(servicoTesteExiste($pdo, 'Serviço Rotas 2'), 'gestor edita serviço', $r);
    $r = $g->post('gestao/index.php?m=servicos&a=guardar', ['nome' => '', 'preco' => '0', 'csrf' => $csrf]);
    $r = $g->get('gestao/index.php?m=servicos&a=listar');
    ok(str_contains($r['html'], 'O nome e o preço são obrigatórios'), 'erro de validação chega por mensagem', $r);

    // barbeiro com CSRF válido a chamar uma ação de gestor
    $rb = $b->get('gestao/index.php?m=agenda&a=listar');
    $r = $b->post('gestao/index.php?m=servicos&a=apagar', ['id' => $id, 'csrf' => Sessao::csrf($rb['html'])]);
    ok(servicoTesteExiste($pdo, 'Serviço Rotas 2'), 'barbeiro NÃO consegue apagar serviço (POST direto)', $r);

    $r = $g->post('gestao/index.php?m=servicos&a=apagar', ['id' => $id, 'csrf' => $csrf]);
    ok(!servicoTesteExiste($pdo, 'Serviço Rotas 2'), 'gestor desativa serviço', $r);

    $r = $g->post('gestao/index.php?m=fornecedores&a=guardar', ['nome' => 'Fornecedor Rotas', 'csrf' => $csrf]);
    $n = (int)$pdo->query("SELECT COUNT(*) FROM fornecedores WHERE barbearia_id = 1 AND nome = 'Fornecedor Rotas'")->fetchColumn();
    ok($n === 1 && $r['status'] === 302, 'gestor cria fornecedor', $r);

    teste_definicoes_antecedencia($g);
}

/** Definições: campo da antecedência para cancelar/remarcar na app. */
function antecedenciaNaBd(PDO $pdo): ?string {
    $v = $pdo->query("SELECT valor FROM configuracoes WHERE barbearia_id = 1 AND chave = 'antecedencia_alteracao_horas'")->fetchColumn();
    return $v === false ? null : (string)$v;
}

function teste_definicoes_antecedencia(Sessao $g): void {
    global $pdo;
    $antes = antecedenciaNaBd($pdo);
    $r = $g->get('gestao/index.php?m=definicoes&a=editar');
    ok(str_contains($r['html'], 'name="antecedencia_alteracao_horas"') && str_contains($r['html'], 'Cancelar/remarcar na app até'),
       'Definições mostra o campo da antecedência', $r);

    // O guardar grava todos os campos: envia os valores atuais para não mexer no resto da configuração
    $cfg  = $pdo->query("SELECT chave, valor FROM configuracoes WHERE barbearia_id = 1")->fetchAll(PDO::FETCH_KEY_PAIR);
    $barb = $pdo->query("SELECT nome, morada FROM barbearias WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $form = ['nome' => $barb['nome'], 'morada' => $barb['morada'], 'csrf' => Sessao::csrf($r['html'])];
    foreach (['slogan', 'sobre', 'hora_abertura', 'hora_fecho', 'tema_cor', 'tema_fundo', 'tema_layout', 'tema_hero', 'tema_fonte',
              'link_instagram', 'link_facebook', 'galeria_img_1', 'galeria_img_2', 'galeria_img_3'] as $k) {
        if (isset($cfg[$k])) $form[$k] = $cfg[$k];
    }
    try {
        $r = $g->post('gestao/index.php?m=definicoes&a=guardar', $form + ['antecedencia_alteracao_horas' => '12']);
        ok($r['status'] === 302 && antecedenciaNaBd($pdo) === '12', 'guardar grava a antecedência (12)', $r);
        $r = $g->post('gestao/index.php?m=definicoes&a=guardar', $form + ['antecedencia_alteracao_horas' => '200']);
        $r = $g->get('gestao/index.php?m=definicoes&a=editar');
        ok(antecedenciaNaBd($pdo) === '12' && str_contains($r['html'], 'entre 0 e 168'), 'antecedência 200 é recusada com mensagem', $r);
        ok(str_contains($r['html'], 'name="antecedencia_alteracao_horas"') && str_contains($r['html'], 'value="12"'), 'campo mostra o valor gravado', $r);
    } finally {
        $pdo->prepare("DELETE FROM configuracoes WHERE barbearia_id = 1 AND chave = 'antecedencia_alteracao_horas'")->execute();
        if ($antes !== null) {
            $pdo->prepare("INSERT INTO configuracoes (barbearia_id, chave, valor) VALUES (1, 'antecedencia_alteracao_horas', ?)")->execute([$antes]);
        }
    }
}

/* ===================== Requisitos web: pesquisa na agenda ===================== */
function teste_pesquisa_agenda(): void {
    global $BASE, $pdo;
    criarMarcacaoTeste($pdo);   // "Cliente Rotas", 919990001, amanhã, barbeiro de teste
    // Mesmo nome noutra barbearia: nunca pode aparecer
    $bid2 = (int)$pdo->query("SELECT id FROM barbearias WHERE id <> 1 ORDER BY id LIMIT 1")->fetchColumn();
    $sv2  = (int)$pdo->query("SELECT id FROM servicos WHERE barbearia_id = $bid2 LIMIT 1")->fetchColumn();
    $bb2  = (int)$pdo->query("SELECT id FROM utilizadores WHERE barbearia_id = $bid2 LIMIT 1")->fetchColumn();
    if ($bid2 && $sv2 && $bb2) {
        $pdo->prepare("INSERT INTO clientes (barbearia_id, nome, telemovel, email) VALUES (?, 'Cliente Rotas Navalha', '919990002', 'rotas2@example.com')")->execute([$bid2]);
        $cli2 = (int)$pdo->lastInsertId();
        $ini = (new DateTime('tomorrow'))->setTime(11, 0)->format('Y-m-d H:i:s');
        $pdo->prepare("INSERT INTO marcacoes (barbearia_id, cliente_id, barbeiro_id, servico_id, inicio, fim, estado) VALUES (?, ?, ?, ?, ?, DATE_ADD(?, INTERVAL 30 MINUTE), 'confirmada')")
            ->execute([$bid2, $cli2, $bb2, $sv2, $ini, $ini]);
        $GLOBALS['LIMPEZA'][] = "DELETE FROM marcacoes WHERE cliente_id = $cli2";
        $GLOBALS['LIMPEZA'][] = "DELETE FROM clientes WHERE id = $cli2";
    }
    $g = new Sessao($BASE); $g->login(TESTE_GESTOR);
    $b = new Sessao($BASE); $b->login(TESTE_BARBEIRO);
    $url = fn(string $q) => 'gestao/index.php?m=agenda&a=listar&vista=proximas&q=' . rawurlencode($q);

    $r = $g->get($url('Rotas'));
    ok(str_contains($r['html'], 'Cliente Rotas') && !str_contains($r['html'], 'Navalha'), 'pesquisa pelo nome encontra e não mostra outra barbearia', $r);
    ok(str_contains($r['html'], 'name="q"') && str_contains($r['html'], 'value="Rotas"'), 'o campo de pesquisa mantém o texto', $r);
    $r = $g->get($url('99900'));
    ok(str_contains($r['html'], 'Cliente Rotas'), 'pesquisa por parte do telemóvel', $r);
    $r = $g->get($url('%'));
    ok(!str_contains($r['html'], 'Cliente Rotas') && semErrosPhp($r['html']), '"%" é texto, não um curinga', $r);
    $r = $g->get($url('Ninguem Com Este Nome'));
    ok(!str_contains($r['html'], 'Cliente Rotas'), 'pesquisa sem resultados', $r);
    $r = $b->get($url('Rotas'));
    ok(str_contains($r['html'], 'Cliente Rotas'), 'barbeiro encontra as suas marcações', $r);
}

/* ===================== Requisitos web: login robusto, cookie e 2FA ===================== */
function teste_login_seguro(): void {
    global $BASE, $pdo;
    require_once __DIR__ . '/../../../config/totp.php';
    $limpar = fn() => $pdo->exec("DELETE FROM tentativas_login WHERE email IN ('" . TESTE_GESTOR . "','" . TESTE_BARBEIRO . "')");
    $limpar();

    // CSRF obrigatório
    $s = new Sessao($BASE);
    $r = $s->post('gestao/login.php', ['email' => TESTE_GESTOR, 'password' => TESTE_PASSWORD]);
    ok($r['status'] === 200 && !str_contains($r['local'], 'index.php'), 'login sem CSRF não entra', $r);

    // Sessão regenerada no login
    $s = new Sessao($BASE);
    $s->get('gestao/login.php');
    $antes = $s->cookie('PHPSESSID');
    ok($s->login(TESTE_GESTOR) && $antes !== null && $s->cookie('PHPSESSID') !== $antes, 'login certo regenera o id da sessão');

    // Cookie "Lembrar o meu email" (só o email, HttpOnly)
    $s = new Sessao($BASE);
    $f = $s->get('gestao/login.php');
    ok(str_contains($f['html'], 'name="lembrar_email"'), 'login tem a opção "Lembrar o meu email"', $f);
    $s->post('gestao/login.php', ['email' => TESTE_GESTOR, 'password' => TESTE_PASSWORD, 'lembrar_email' => '1', 'csrf' => Sessao::csrf($f['html'])]);
    $linha = (string)$s->cookieLinha('bf_email');
    ok(str_starts_with($linha, '#HttpOnly_') && rawurldecode((string)$s->cookie('bf_email')) === TESTE_GESTOR, 'cookie bf_email HttpOnly com o email');
    $s->get('gestao/logout.php');
    $r = $s->get('gestao/login.php');
    ok(str_contains($r['html'], 'value="' . TESTE_GESTOR . '"'), 'o login seguinte já traz o email', $r);
    $s->post('gestao/login.php', ['email' => TESTE_GESTOR, 'password' => TESTE_PASSWORD, 'csrf' => Sessao::csrf($r['html'])]);
    ok($s->cookie('bf_email') === null, 'sem "Lembrar", o cookie é apagado');

    // Limite de tentativas: 5 falhas por email em 15 min
    $s = new Sessao($BASE);
    for ($i = 0; $i < 5; $i++) $s->login(TESTE_GESTOR, 'errada-' . $i);
    ok(!$s->login(TESTE_GESTOR) && str_contains($s->ultima['html'] ?? '', 'Demasiadas tentativas'), '6.º login (mesmo certo) bloqueado com mensagem', $s->ultima);
    $limpar();

    // 2FA: com a senha certa e sem o código não se entra em nada
    $segredo = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
    $pdo->prepare("UPDATE utilizadores SET totp_segredo = ?, totp_ativo = 1 WHERE email = ?")->execute([$segredo, TESTE_BARBEIRO]);
    try {
        $s = new Sessao($BASE);
        $f = $s->get('gestao/login.php');
        $r = $s->post('gestao/login.php', ['email' => TESTE_BARBEIRO, 'password' => TESTE_PASSWORD, 'csrf' => Sessao::csrf($f['html'])]);
        ok($r['status'] === 200 && str_contains($r['html'], 'name="codigo_2fa"'), 'senha certa com 2FA pede o código da app', $r);
        $r = $s->get('gestao/index.php?m=agenda&a=listar');
        ok($r['status'] === 302 && str_contains($r['local'], 'login.php'), 'sem o código não abre a gestão', $r);
        for ($i = 0; $i < 5; $i++) {
            $f = $s->get('gestao/login.php');
            $r = $s->post('gestao/login.php', ['codigo_2fa' => '000000', 'csrf' => Sessao::csrf($f['html'])]);
        }
        ok(!str_contains($r['html'], 'name="codigo_2fa"') && str_contains($r['html'], 'name="password"'), '5 códigos errados voltam ao passo da senha', $r);
        $s = new Sessao($BASE);
        ok($s->login(TESTE_BARBEIRO, TESTE_PASSWORD, totpCodigo($segredo, time())), 'código certo da app entra', $s->ultima);
    } finally {
        $pdo->prepare("UPDATE utilizadores SET totp_segredo = NULL, totp_ativo = 0 WHERE email = ?")->execute([TESTE_BARBEIRO]);
        $limpar();
    }
}

/* ===================== Requisitos web: ativar/desativar 2FA no Perfil ===================== */
function totpAtivo(PDO $pdo, string $email): int {
    $st = $pdo->prepare("SELECT totp_ativo FROM utilizadores WHERE email = ?");
    $st->execute([$email]);
    return (int)$st->fetchColumn();
}

function teste_2fa_perfil(): void {
    global $BASE, $pdo;
    require_once __DIR__ . '/../../../config/totp.php';
    try {
        $g = new Sessao($BASE); $g->login(TESTE_GESTOR);
        $r = $g->get('gestao/index.php?m=perfil&a=editar');
        preg_match('/id="chave2fa"[^>]*>([A-Z2-7]{16,})</', $r['html'], $m);
        $chave = $m[1] ?? '';
        ok(str_contains($r['html'], 'Ativar 2FA') && $chave !== '' && str_contains($r['html'], 'assets/js/qrcode.js'), 'Perfil mostra "Ativar 2FA", a chave e o QR', $r);

        $r = $g->post('gestao/index.php?m=perfil&a=ativar_dois_fatores', ['codigo' => '000000', 'csrf' => Sessao::csrf($r['html'])]);
        ok(totpAtivo($pdo, TESTE_GESTOR) === 0, 'código errado não ativa o 2FA', $r);
        $r = $g->get('gestao/index.php?m=perfil&a=editar');
        $r = $g->post('gestao/index.php?m=perfil&a=ativar_dois_fatores', ['codigo' => totpCodigo($chave, time()), 'csrf' => Sessao::csrf($r['html'])]);
        ok(totpAtivo($pdo, TESTE_GESTOR) === 1 && $r['status'] === 302, 'código certo ativa o 2FA', $r);

        $s = new Sessao($BASE);
        ok(!$s->login(TESTE_GESTOR) && str_contains($s->ultima['html'] ?? '', 'name="codigo_2fa"'), 'o login seguinte pede o código da app', $s->ultima);
        $codigoLogin = totpCodigo($chave, time());
        ok($s->login(TESTE_GESTOR, TESTE_PASSWORD, $codigoLogin), 'e entra com o código', $s->ultima);
        ok(!(new Sessao($BASE))->login(TESTE_GESTOR, TESTE_PASSWORD, $codigoLogin), 'o mesmo código 2FA não serve para outro login');
        $pdo->exec("DELETE FROM tentativas_login WHERE email = '" . TESTE_GESTOR . "'");

        $r = $g->get('gestao/index.php?m=perfil&a=editar');
        ok(str_contains($r['html'], 'Desativar 2FA'), 'com 2FA ativo o Perfil mostra "Desativar 2FA"', $r);
        $csrf = Sessao::csrf($r['html']);
        $g->post('gestao/index.php?m=perfil&a=desativar_dois_fatores', ['password' => 'errada', 'codigo' => totpCodigo($chave, time()), 'csrf' => $csrf]);
        ok(totpAtivo($pdo, TESTE_GESTOR) === 1, 'desativar com a senha errada é recusado');
        // O código do login já foi gasto: desativar usa o código seguinte (aceite pela janela de ±30 s)
        $g->post('gestao/index.php?m=perfil&a=desativar_dois_fatores', ['password' => TESTE_PASSWORD, 'codigo' => totpCodigo($chave, time()), 'csrf' => $csrf]);
        ok(totpAtivo($pdo, TESTE_GESTOR) === 1, 'desativar com um código já usado no login é recusado');
        $g->post('gestao/index.php?m=perfil&a=desativar_dois_fatores', ['password' => TESTE_PASSWORD, 'codigo' => totpCodigo($chave, time() + 30), 'csrf' => $csrf]);
        ok(totpAtivo($pdo, TESTE_GESTOR) === 0, 'desativar com senha e código desliga o 2FA');
    } finally {
        $pdo->prepare("UPDATE utilizadores SET totp_segredo = NULL, totp_ativo = 0 WHERE email = ?")->execute([TESTE_GESTOR]);
    }
}

/* ===================== Requisitos web: mudar e recuperar a senha com código por email ===================== */
/** Pede o código no Perfil e lê-o do ecrã (modo dev: api_dev_devolver_codigo na BD local). */
function pedirCodigoSenha(Sessao $s, string $csrf, bool $forcado = false): string {
    $s->post('gestao/index.php?m=perfil&a=enviar_codigo', ['csrf' => $csrf]);
    $r = $s->get('gestao/index.php?m=perfil&a=editar' . ($forcado ? '&force=1' : ''));
    return preg_match('/Código: (\d{6})/', $r['html'], $m) ? $m[1] : '';
}

function senhaFunciona(string $email, string $senha): bool {
    global $BASE;
    return (new Sessao($BASE))->login($email, $senha);
}

function teste_senha_com_codigo(): void {
    global $BASE, $pdo;
    $repor = fn() => $pdo->prepare("UPDATE utilizadores SET password_hash = ? WHERE email = ?")->execute([password_hash(TESTE_PASSWORD, PASSWORD_DEFAULT), TESTE_GESTOR]);
    $limparTent = fn() => $pdo->exec("DELETE FROM tentativas_login WHERE email = '" . TESTE_GESTOR . "'");
    try {
        $g = new Sessao($BASE); $g->login(TESTE_GESTOR);
        $r = $g->get('gestao/index.php?m=perfil&a=editar');
        ok(str_contains($r['html'], 'Enviar código'), 'Perfil tem "Enviar código" para mudar a senha', $r);
        $csrf = Sessao::csrf($r['html']);
        $codigo = pedirCodigoSenha($g, $csrf);
        ok(preg_match('/^\d{6}$/', $codigo) === 1, 'o código aparece no ecrã em modo dev');
        $n = (int)$pdo->query("SELECT COUNT(*) FROM codigos_seguranca cs JOIN utilizadores u ON u.id = cs.utilizador_id WHERE u.email = '" . TESTE_GESTOR . "' AND cs.usado = 0 AND cs.codigo_hash <> '$codigo'")->fetchColumn();
        ok($n === 1, 'o código fica guardado só como hash');

        $errado = $codigo === '000000' ? '111111' : '000000';
        $g->post('gestao/index.php?m=perfil&a=alterar_password', ['codigo' => $errado, 'nova_password' => 'Nova!2026x', 'confirmar_password' => 'Nova!2026x', 'csrf' => $csrf]);
        ok(senhaFunciona(TESTE_GESTOR, TESTE_PASSWORD), 'código errado não muda a senha');
        $g->post('gestao/index.php?m=perfil&a=alterar_password', ['codigo' => $codigo, 'nova_password' => 'abc', 'confirmar_password' => 'abc', 'csrf' => $csrf]);
        $r = $g->get('gestao/index.php?m=perfil&a=editar');
        ok(senhaFunciona(TESTE_GESTOR, TESTE_PASSWORD) && str_contains($r['html'], '8 caracteres'), 'senha fraca recusada com mensagem', $r);
        $g->post('gestao/index.php?m=perfil&a=alterar_password', ['codigo' => $codigo, 'nova_password' => 'Nova!2026x', 'confirmar_password' => 'Nova!2026x', 'csrf' => $csrf]);
        ok(senhaFunciona(TESTE_GESTOR, 'Nova!2026x'), 'código certo muda a senha');
        $repor();
        $g->post('gestao/index.php?m=perfil&a=alterar_password', ['codigo' => $codigo, 'nova_password' => 'Outra!2026x', 'confirmar_password' => 'Outra!2026x', 'csrf' => $csrf]);
        ok(senhaFunciona(TESTE_GESTOR, TESTE_PASSWORD), 'o mesmo código não serve duas vezes');

        // 5 códigos errados gastam o código, mesmo que depois chegue o certo
        $codigo = pedirCodigoSenha($g, $csrf);
        for ($i = 0; $i < 5; $i++) {
            $g->post('gestao/index.php?m=perfil&a=alterar_password', ['codigo' => $codigo === '000000' ? '111111' : '000000', 'nova_password' => 'Nova!2026x', 'confirmar_password' => 'Nova!2026x', 'csrf' => $csrf]);
        }
        $g->post('gestao/index.php?m=perfil&a=alterar_password', ['codigo' => $codigo, 'nova_password' => 'Nova!2026x', 'confirmar_password' => 'Nova!2026x', 'csrf' => $csrf]);
        ok(senhaFunciona(TESTE_GESTOR, TESTE_PASSWORD), 'depois de 5 códigos errados o certo já não serve');

        // Recuperar a senha (a resposta não revela se o email existe)
        $a = new Sessao($BASE);
        $f = $a->get('gestao/recuperar.php');
        ok($f['status'] === 200 && str_contains($f['html'], 'name="email"'), 'recuperar.php pede o email', $f);
        $r1 = $a->post('gestao/recuperar.php', ['email' => 'nao.existe.rotas@example.com', 'csrf' => Sessao::csrf($f['html'])]);
        $b = new Sessao($BASE);
        $f = $b->get('gestao/recuperar.php');
        $r2 = $b->post('gestao/recuperar.php', ['email' => TESTE_GESTOR, 'csrf' => Sessao::csrf($f['html'])]);
        ok($r1['status'] === $r2['status'] && $r1['local'] === $r2['local'] && $r1['html'] === $r2['html'], 'email inexistente e existente têm a mesma resposta', $r2);
        $p2 = $b->get('gestao/recuperar.php?passo=2');
        $codigo = preg_match('/Código: (\d{6})/', $p2['html'], $m) ? $m[1] : '';
        ok($codigo !== '' && str_contains($p2['html'], 'name="codigo"'), 'passo 2 pede o código (em modo dev mostra-o)', $p2);
        $r = $b->post('gestao/recuperar.php?passo=2', ['email' => TESTE_GESTOR, 'codigo' => $codigo, 'nova_password' => 'Recup!2026x', 'confirmar_password' => 'Recup!2026x', 'csrf' => Sessao::csrf($p2['html'])]);
        ok($r['status'] === 302 && str_contains($r['local'], 'login.php') && senhaFunciona(TESTE_GESTOR, 'Recup!2026x'), 'recuperar com o código muda a senha e volta ao login', $r);
    } finally {
        $repor();
        $limparTent();
        $pdo->exec("DELETE cs FROM codigos_seguranca cs JOIN utilizadores u ON u.id = cs.utilizador_id WHERE u.email IN ('" . TESTE_GESTOR . "','" . TESTE_BARBEIRO . "')");
    }
}

/* ===================== Auditoria de privilégios e separação entre barbearias ===================== */
/** Impressão digital dos dados da barbearia 1 (RL Barber): se mudar, alguém de fora mexeu nela. */
function impressaoBarbearia1(PDO $pdo): string {
    $partes = [];
    foreach ([
        "SELECT id, nome, preco, ativo FROM servicos WHERE barbearia_id = 1 ORDER BY id",
        "SELECT id, nome, email, tipo, ativo, password_hash, convite_token_hash, totp_ativo FROM utilizadores WHERE barbearia_id = 1 ORDER BY id",
        "SELECT id, nome, barbeiro_id, ativo FROM bancadas WHERE barbearia_id = 1 ORDER BY id",
        "SELECT id, nome, stock_geral, ativo FROM materiais WHERE barbearia_id = 1 ORDER BY id",
        "SELECT id, nome, nif FROM fornecedores WHERE barbearia_id = 1 ORDER BY id",
        "SELECT id, estado, inicio FROM marcacoes WHERE barbearia_id = 1 ORDER BY id",
        "SELECT chave, valor FROM configuracoes WHERE barbearia_id = 1 ORDER BY chave",
        "SELECT nome, morada FROM barbearias WHERE id = 1",
        "SELECT bm.bancada_id, bm.material_id, bm.quantidade FROM bancada_materiais bm JOIN bancadas b ON b.id = bm.bancada_id WHERE b.barbearia_id = 1 ORDER BY 1, 2",
    ] as $sql) {
        $partes[] = json_encode($pdo->query($sql)->fetchAll(PDO::FETCH_NUM));
    }
    return md5(implode('|', $partes));
}

function teste_auditoria_privilegios(): void {
    global $BASE, $pdo;
    $GLOBALS['LIMPEZA'][] = "DELETE FROM utilizadores WHERE email = 'gestor.outra.rotas@example.com'";
    $GLOBALS['LIMPEZA'][] = "DELETE FROM bancadas WHERE barbearia_id = 2 AND nome LIKE 'Bancada Auditoria%'";
    $pdo->prepare("INSERT INTO utilizadores (nome, email, password_hash, tipo, ativo, barbearia_id) VALUES ('Gestor Outra Rotas', 'gestor.outra.rotas@example.com', ?, 'gestor', 1, 2)")
        ->execute([password_hash(TESTE_PASSWORD, PASSWORD_DEFAULT)]);

    // Alvos da RL Barber (barbearia 1)
    $marc  = criarMarcacaoTeste($pdo);
    $serv  = (int)$pdo->query("SELECT id FROM servicos WHERE barbearia_id = 1 AND ativo = 1 LIMIT 1")->fetchColumn();
    $servN = (string)$pdo->query("SELECT nome FROM servicos WHERE id = $serv")->fetchColumn();
    $barb  = (int)$pdo->query("SELECT id FROM utilizadores WHERE email = '" . TESTE_BARBEIRO . "'")->fetchColumn();
    $banc  = (int)$pdo->query("SELECT id FROM bancadas WHERE barbearia_id = 1 LIMIT 1")->fetchColumn();
    $mat   = (int)$pdo->query("SELECT id FROM materiais WHERE barbearia_id = 1 AND ativo = 1 LIMIT 1")->fetchColumn();
    $forn  = (int)$pdo->query("SELECT id FROM fornecedores WHERE barbearia_id = 1 LIMIT 1")->fetchColumn();
    $fornN = (string)$pdo->query("SELECT nome FROM fornecedores WHERE id = $forn")->fetchColumn();
    $antes = impressaoBarbearia1($pdo);

    // 1) Gestor de OUTRA barbearia (Navalha de Ouro) ataca a RL Barber com ids dela
    $o = new Sessao($BASE);
    ok($o->login('gestor.outra.rotas@example.com'), 'gestor de outra barbearia entra');
    $csrf = Sessao::csrf($o->get('gestao/index.php?m=servicos&a=listar')['html']);
    $ataques = [
        ['servicos', 'apagar', ['id' => $serv]],
        ['servicos', 'guardar', ['id' => $serv, 'nome' => 'Atacado', 'duracao_minutos' => 30, 'preco' => '1']],
        ['barbeiros', 'apagar', ['id' => $barb]],
        ['barbeiros', 'ativar', ['id' => $barb]],
        ['barbeiros', 'editar', ['id' => $barb, 'nome' => 'Atacado', 'telefone' => '', 'bancada_id' => $banc]],
        ['barbeiros', 'reenviar_convite', ['id' => $barb]],
        ['bancadas', 'apagar', ['id' => $banc]],
        ['bancadas', 'ativar', ['id' => $banc]],
        ['bancadas', 'editar', ['id' => $banc, 'nome' => 'Atacada', 'barbeiro_id' => '']],
        ['fornecedores', 'guardar', ['id' => $forn, 'nome' => 'Atacado']],
        ['stock', 'apagar', ['id' => $mat]],
        ['stock', 'guardar', ['id' => $mat, 'nome' => 'Atacado', 'unidade' => 'un', 'stock_geral' => '999', 'stock_minimo' => '0']],
        ['stock', 'transferir', ['material_id' => $mat, 'bancada_id' => $banc, 'quantidade' => '1']],
        ['agenda', 'estado', ['id' => $marc, 'estado' => 'cancelada']],
    ];
    foreach ($ataques as [$m, $a, $dados]) $o->post("gestao/index.php?m=$m&a=$a", $dados + ['csrf' => $csrf]);
    ok(impressaoBarbearia1($pdo) === $antes, 'gestor de outra barbearia não altera nada da RL Barber (14 ações com ids dela)');

    // Leitura: o "?editar=<id da RL Barber>" não pode mostrar os dados dela no formulário
    $r = $o->get("gestao/index.php?m=servicos&a=listar&editar=$serv");
    ok(!str_contains($r['html'], 'value="' . htmlspecialchars($servN) . '"'), 'serviço da RL Barber não aparece no formulário de outra barbearia', $r);
    $r = $o->get("gestao/index.php?m=fornecedores&a=listar&editar=$forn");
    ok($fornN === '' || !str_contains($r['html'], 'value="' . htmlspecialchars($fornN) . '"'), 'fornecedor da RL Barber não aparece', $r);
    $r = $o->get("gestao/index.php?m=barbeiros&a=listar&editar=$barb");
    ok(!str_contains($r['html'], 'Barbeiro Teste'), 'barbeiro da RL Barber não aparece', $r);
    $r = $o->get('gestao/index.php?m=agenda&a=listar&vista=proximas');
    // (pelo telemóvel do cliente de teste da RL Barber: outro teste cria um "Cliente Rotas Navalha" na barbearia 2)
    ok(!str_contains($r['html'], '919990001'), 'agenda de outra barbearia não mostra clientes da RL Barber', $r);

    // Bancada da própria barbearia com um barbeiro de OUTRA barbearia: não pode ficar ligada (a criar e a editar).
    // Barbeiro da RL Barber SEM bancada (com bancada, a chave única barbeiro_id escondia o problema).
    $GLOBALS['LIMPEZA'][] = "DELETE FROM utilizadores WHERE email = 'barbeiro.solto.rotas@example.com'";
    $pdo->prepare("INSERT INTO utilizadores (nome, email, password_hash, tipo, ativo, barbearia_id) VALUES ('Barbeiro Solto RL', 'barbeiro.solto.rotas@example.com', ?, 'barbeiro', 1, 1)")
        ->execute([password_hash(TESTE_PASSWORD, PASSWORD_DEFAULT)]);
    $solto = (int)$pdo->lastInsertId();
    array_unshift($GLOBALS['LIMPEZA'], "DELETE FROM bancadas WHERE barbeiro_id = $solto");
    $o->post('gestao/index.php?m=bancadas&a=criar', ['nome' => 'Bancada Auditoria', 'barbeiro_id' => $solto, 'csrf' => $csrf]);
    $ligada = (int)$pdo->query("SELECT COUNT(*) FROM bancadas WHERE barbeiro_id = $solto")->fetchColumn();
    ok($ligada === 0, 'criar: não se atribui a uma bancada um barbeiro de outra barbearia');
    $o->post('gestao/index.php?m=bancadas&a=criar', ['nome' => 'Bancada Auditoria Livre', 'barbeiro_id' => '', 'csrf' => $csrf]);
    $propria = (int)$pdo->query("SELECT id FROM bancadas WHERE barbearia_id = 2 AND nome = 'Bancada Auditoria Livre' LIMIT 1")->fetchColumn();
    ok($propria > 0, 'a bancada sem barbeiro é criada normalmente');
    $o->post('gestao/index.php?m=bancadas&a=editar', ['id' => $propria, 'nome' => 'Bancada Auditoria Livre', 'barbeiro_id' => $solto, 'csrf' => $csrf]);
    ok((int)$pdo->query("SELECT COUNT(*) FROM bancadas WHERE barbeiro_id = $solto")->fetchColumn() === 0, 'editar: não se atribui um barbeiro de outra barbearia');
    $r = $o->get('gestao/index.php?m=bancadas&a=listar');
    ok(!str_contains($r['html'], 'Barbeiro Solto RL'), 'a lista de bancadas de outra barbearia não mostra barbeiros da RL Barber', $r);

    // 2) Barbeiro: nenhuma ação de gestor (GET e POST) e nada muda
    $antes = impressaoBarbearia1($pdo);   // de novo: o "barbeiro solto" acima foi criado depois da 1.ª impressão
    $b = new Sessao($BASE); $b->login(TESTE_BARBEIRO);
    $csrfB = Sessao::csrf($b->get('gestao/index.php?m=agenda&a=listar')['html']);
    $recusadas = 0; $total = 0;
    foreach (['servicos' => ['listar', 'guardar', 'apagar'], 'barbeiros' => ['listar', 'criar', 'editar', 'apagar', 'ativar', 'reenviar_convite'],
              'bancadas' => ['listar', 'criar', 'editar', 'apagar', 'ativar'], 'fornecedores' => ['listar', 'guardar'],
              'definicoes' => ['editar', 'guardar'], 'stock' => ['guardar', 'apagar', 'transferir'], 'pedidos' => ['listar', 'aprovar', 'rejeitar', 'entregar']] as $m => $acoes) {
        foreach ($acoes as $a) {
            $total++;
            // Recusa = o index devolve o dashboard com "Página não encontrada" (POST → redirect; GET → mesma página)
            $r = $b->post("gestao/index.php?m=$m&a=$a", ['id' => $serv, 'nome' => 'Atacado', 'csrf' => $csrfB]);
            $destino = $r['status'] === 302 ? $b->get('gestao/' . $r['local']) : $r;
            if ((str_contains($r['local'], 'm=dashboard') || $r['status'] === 200) && str_contains($destino['html'], 'Página não encontrada')) $recusadas++;
        }
    }
    ok($recusadas === $total && impressaoBarbearia1($pdo) === $antes, "barbeiro: as $total ações de gestor são recusadas e nada muda ($recusadas recusadas)");
}

/** Cabeçalho Set-Cookie do PHPSESSID de uma página (pedido sem cookies). */
function cookieSessaoDe(string $url): string {
    global $BASE;
    $ch = curl_init($BASE . $url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_NOBODY => false]);
    $resp = (string)curl_exec($ch);
    curl_close($ch);
    return preg_match('/^Set-Cookie:\s*(PHPSESSID=[^\r\n]+)/mi', $resp, $m) ? $m[1] : '';
}

function teste_cookie_sessao(): void {
    foreach (['gestao/login.php', 'index.php?slug=rlbarber', 'gestao/recuperar.php'] as $url) {
        $c = cookieSessaoDe($url);
        ok($c !== '' && stripos($c, 'HttpOnly') !== false && stripos($c, 'SameSite=Lax') !== false, "cookie de sessão HttpOnly e SameSite=Lax em $url ($c)");
    }
    // use_strict_mode: um id de sessão inventado pelo atacante não é aceite (o servidor cria outro)
    global $BASE;
    $inventado = 'atacante' . bin2hex(random_bytes(8));   // novo em cada execução (nunca existiu no servidor)
    $ch = curl_init($BASE . 'gestao/login.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIE => "PHPSESSID=$inventado"]);
    $resp = (string)curl_exec($ch);
    curl_close($ch);
    ok(preg_match('/^Set-Cookie:\s*PHPSESSID=(?!' . $inventado . ')/mi', $resp) === 1, 'id de sessão inventado é substituído (use_strict_mode)');
}

/* ===================== Revisão final: correções de segurança ===================== */
function mediaLoginMs(string $email, string $senha, int $vezes = 3): float {
    global $BASE;
    $total = 0.0;
    for ($i = 0; $i < $vezes; $i++) {
        $s = new Sessao($BASE);
        $f = $s->get('gestao/login.php');
        $t = microtime(true);
        $s->post('gestao/login.php', ['email' => sprintf($email, $i), 'password' => $senha, 'csrf' => Sessao::csrf($f['html'])]);
        $total += (microtime(true) - $t) * 1000;
    }
    return $total / $vezes;
}

function teste_revisao_seguranca(): void {
    global $BASE, $pdo;
    require_once __DIR__ . '/../../../config/totp.php';
    $limpar = fn() => $pdo->exec("DELETE FROM tentativas_login WHERE email LIKE '%rotas%@%' OR email IN ('" . TESTE_GESTOR . "','" . TESTE_BARBEIRO . "')");
    $limpar();
    $hashTeste = password_hash(TESTE_PASSWORD, PASSWORD_DEFAULT);
    try {
        // C1: o código de recuperação NUNCA aparece no ecrã para um email real (só para domínios de teste)
        $pdo->prepare("INSERT INTO utilizadores (nome, email, password_hash, tipo, ativo, barbearia_id) VALUES ('Recuperar Rotas', 'recuperar.rotas@barberflow.pt', ?, 'gestor', 1, 1)")->execute([$hashTeste]);
        $a = new Sessao($BASE);
        $f = $a->get('gestao/recuperar.php');
        $a->post('gestao/recuperar.php', ['email' => 'recuperar.rotas@barberflow.pt', 'csrf' => Sessao::csrf($f['html'])]);
        $p2 = $a->get('gestao/recuperar.php?passo=2');
        ok($p2['status'] === 200 && !preg_match('/Código: \d{6}/', $p2['html']), 'recuperar não mostra o código de uma conta real no ecrã', $p2);

        // I3: o passo 1 do recuperar tem limite (5 pedidos por email em 15 min)
        for ($i = 0; $i < 7; $i++) {
            $f = $a->get('gestao/recuperar.php');
            $r = $a->post('gestao/recuperar.php', ['email' => 'recuperar.rotas@barberflow.pt', 'csrf' => Sessao::csrf($f['html'])]);
        }
        $n = (int)$pdo->query("SELECT COUNT(*) FROM codigos_seguranca cs JOIN utilizadores u ON u.id = cs.utilizador_id WHERE u.email = 'recuperar.rotas@barberflow.pt'")->fetchColumn();
        ok($n <= 5, "recuperar: no máximo 5 códigos por email em 15 min ($n criados)");

        // I2: códigos 2FA errados contam para o limite de tentativas (não basta repetir a senha)
        $segredo = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $pdo->prepare("UPDATE utilizadores SET totp_segredo = ?, totp_ativo = 1 WHERE email = ?")->execute([$segredo, TESTE_BARBEIRO]);
        for ($ronda = 0; $ronda < 2; $ronda++) {
            $s = new Sessao($BASE);
            $f = $s->get('gestao/login.php');
            $r = $s->post('gestao/login.php', ['email' => TESTE_BARBEIRO, 'password' => TESTE_PASSWORD, 'csrf' => Sessao::csrf($f['html'])]);
            for ($i = 0; $i < 5 && str_contains($r['html'], 'name="codigo_2fa"'); $i++) {
                $r = $s->post('gestao/login.php', ['codigo_2fa' => '000000', 'csrf' => Sessao::csrf($r['html'])]);
            }
        }
        $s = new Sessao($BASE);
        ok(!$s->login(TESTE_BARBEIRO, TESTE_PASSWORD, totpCodigo($segredo, time())) && str_contains($s->ultima['html'] ?? '', 'Demasiadas tentativas'),
           'depois de muitos códigos 2FA errados o login fica bloqueado', $s->ultima);
        $pdo->prepare("UPDATE utilizadores SET totp_segredo = NULL, totp_ativo = 0 WHERE email = ?")->execute([TESTE_BARBEIRO]);
        $limpar();

        // I4: um email inexistente não responde muito mais depressa do que um existente (não revela contas)
        $semConta = mediaLoginMs('tempo.rotas.%d@example.com', 'errada-1');
        $comConta = mediaLoginMs(TESTE_GESTOR, 'errada-1');
        ok($semConta >= 0.6 * $comConta, sprintf('login: email inexistente demora como um existente (%.0f ms vs %.0f ms)', $semConta, $comConta));
    } finally {
        $pdo->prepare("UPDATE utilizadores SET totp_segredo = NULL, totp_ativo = 0 WHERE email = ?")->execute([TESTE_BARBEIRO]);
        $pdo->exec("DELETE FROM utilizadores WHERE email = 'recuperar.rotas@barberflow.pt'");
        $limpar();
    }
}

/* ===================== Requisitos web: convite e ativação de barbeiros ===================== */
function linkConvite(string $html): string {
    return preg_match('#ativar\.php\?t=([0-9a-f]{64})#', $html, $m) ? $m[1] : '';
}

/* ===================== Pedido do professor: estado do 2FA na lista de barbeiros ===================== */
function linhaBarbeiro(string $html, string $email): string {
    foreach (explode('</tr>', $html) as $linha) {
        if (str_contains($linha, $email)) return $linha;
    }
    return '';
}

function teste_barbeiros_2fa(): void {
    global $BASE, $pdo;
    $g = new Sessao($BASE); $g->login(TESTE_GESTOR);
    try {
        $pdo->prepare("UPDATE utilizadores SET totp_ativo = 0 WHERE email = ?")->execute([TESTE_BARBEIRO]);
        $b = new Sessao($BASE); $b->login(TESTE_BARBEIRO);
        $rb = $b->get('gestao/index.php?m=barbeiros&a=listar');
        ok(!str_contains($rb['html'], '<th>2FA</th>'), 'o barbeiro não vê a lista da equipa', $rb);

        $r = $g->get('gestao/index.php?m=barbeiros&a=listar');
        ok(str_contains($r['html'], '<th>2FA</th>') && semErrosPhp($r['html']), 'lista de barbeiros tem a coluna 2FA', $r);
        ok(str_contains(linhaBarbeiro($r['html'], TESTE_BARBEIRO), '>Desligada<'), 'barbeiro sem 2FA aparece "Desligada"', $r);

        $pdo->prepare("UPDATE utilizadores SET totp_ativo = 1 WHERE email = ?")->execute([TESTE_BARBEIRO]);
        $r = $g->get('gestao/index.php?m=barbeiros&a=listar');
        ok(str_contains(linhaBarbeiro($r['html'], TESTE_BARBEIRO), '>Ligada<'), 'barbeiro com 2FA aparece "Ligada"', $r);
        ok(!str_contains($r['html'], 'totp_segredo') && !preg_match('/[A-Z2-7]{32}/', linhaBarbeiro($r['html'], TESTE_BARBEIRO)), 'a lista não mostra o segredo do 2FA');

        // Outra barbearia não aparece na lista
        $outro = (string)$pdo->query("SELECT email FROM utilizadores WHERE barbearia_id <> 1 AND tipo = 'barbeiro' LIMIT 1")->fetchColumn();
        if ($outro !== '') ok(!str_contains($r['html'], $outro), 'barbeiros de outra barbearia não aparecem', $r);

    } finally {
        $pdo->prepare("UPDATE utilizadores SET totp_ativo = 0, totp_segredo = NULL WHERE email = ?")->execute([TESTE_BARBEIRO]);
    }
}

function teste_convite_barbeiro(): void {
    global $BASE, $pdo;
    $GLOBALS['LIMPEZA'][] = "DELETE FROM tentativas_login WHERE email LIKE 'convite%.rotas@example.com'";
    $GLOBALS['LIMPEZA'][] = "DELETE FROM utilizadores WHERE email LIKE 'convite%.rotas@example.com'";
    $g = new Sessao($BASE); $g->login(TESTE_GESTOR);
    $r = $g->get('gestao/index.php?m=barbeiros&a=listar');
    $csrf = Sessao::csrf($r['html']);
    ok(str_contains($r['html'], 'name="email"') && !str_contains($r['html'], 'Password temporária'), 'formulário de convite disponível (sem senha temporária)', $r);

    // Convite sem bancada (passou a opcional)
    $r = $g->post('gestao/index.php?m=barbeiros&a=criar', ['nome' => 'Barbeiro Convite Rotas', 'email' => 'convite1.rotas@example.com', 'telefone' => '', 'csrf' => $csrf]);
    ok($r['status'] === 302, 'gestor convida barbeiro sem bancada', $r);
    $r = $g->get('gestao/index.php?m=barbeiros&a=listar');
    $token = linkConvite($r['html']);
    ok(str_contains($r['html'], 'Por ativar') && $token !== '' && str_contains($r['html'], 'Copiar'), 'lista mostra "Por ativar" e o link para copiar (email não saiu)', $r);
    $n = (int)$pdo->query("SELECT COUNT(*) FROM utilizadores WHERE email = 'convite1.rotas@example.com' AND convite_token_hash = '" . hash('sha256', $token) . "'")->fetchColumn();
    ok($n === 1, 'na BD fica só o hash do token');

    $s = new Sessao($BASE);
    ok(!$s->login('convite1.rotas@example.com', 'qualquer1') && str_contains($s->ultima['html'] ?? '', 'Ativa a conta'), 'conta por ativar não entra', $s->ultima);

    // Ativar (o link só serve uma vez)
    $a = new Sessao($BASE);
    $f = $a->get('gestao/ativar.php?t=' . $token);
    ok($f['status'] === 200 && str_contains($f['html'], 'name="nova_password"') && str_contains($f['html'], 'Barbeiro Convite Rotas'), 'link de ativação abre o formulário da senha', $f);
    $r = $a->post('gestao/ativar.php?t=' . $token, ['nova_password' => 'fraca', 'confirmar_password' => 'fraca', 'csrf' => Sessao::csrf($f['html'])]);
    ok($r['status'] === 200 && str_contains($r['html'], '8 caracteres'), 'senha fraca recusada na ativação', $r);
    $r = $a->post('gestao/ativar.php?t=' . $token, ['nova_password' => 'Ativa!2026x', 'confirmar_password' => 'Ativa!2026x', 'csrf' => Sessao::csrf($f['html'])]);
    ok($r['status'] === 302 && str_contains($r['local'], 'login.php'), 'ativação concluída volta ao login', $r);
    ok((new Sessao($BASE))->login('convite1.rotas@example.com', 'Ativa!2026x'), 'barbeiro ativado entra com a senha que escolheu');
    $r = (new Sessao($BASE))->get('gestao/ativar.php?t=' . $token);
    ok(!str_contains($r['html'], 'name="nova_password"') && str_contains($r['html'], 'inválido'), 'o mesmo link não serve outra vez', $r);

    // Reenviar convite invalida o link anterior; link expirado não serve
    $g->post('gestao/index.php?m=barbeiros&a=criar', ['nome' => 'Barbeiro Convite Dois', 'email' => 'convite2.rotas@example.com', 'csrf' => $csrf]);
    $antigo = linkConvite($g->get('gestao/index.php?m=barbeiros&a=listar')['html']);
    $id2 = (int)$pdo->query("SELECT id FROM utilizadores WHERE email = 'convite2.rotas@example.com'")->fetchColumn();
    $r = $g->post('gestao/index.php?m=barbeiros&a=reenviar_convite', ['id' => $id2, 'csrf' => $csrf]);
    $novo = linkConvite($g->get('gestao/index.php?m=barbeiros&a=listar')['html']);
    ok($novo !== '' && $novo !== $antigo, 'reenviar convite gera um link novo', $r);
    ok(str_contains((new Sessao($BASE))->get('gestao/ativar.php?t=' . $antigo)['html'], 'inválido'), 'o link antigo deixa de valer');
    ok(str_contains((new Sessao($BASE))->get('gestao/ativar.php?t=' . $novo)['html'], 'name="nova_password"'), 'o link novo funciona');
    $pdo->exec("UPDATE utilizadores SET convite_expira_em = NOW() - INTERVAL 1 HOUR WHERE id = $id2");
    ok(str_contains((new Sessao($BASE))->get('gestao/ativar.php?t=' . $novo)['html'], 'inválido'), 'link expirado não serve');

    // Barbeiro (perfil) não pode reenviar convites
    $hashAntes = (string)$pdo->query("SELECT convite_token_hash FROM utilizadores WHERE id = $id2")->fetchColumn();
    $b = new Sessao($BASE); $b->login(TESTE_BARBEIRO);
    $rb = $b->get('gestao/index.php?m=agenda&a=listar');
    $b->post('gestao/index.php?m=barbeiros&a=reenviar_convite', ['id' => $id2, 'csrf' => Sessao::csrf($rb['html'])]);
    ok((string)$pdo->query("SELECT convite_token_hash FROM utilizadores WHERE id = $id2")->fetchColumn() === $hashAntes, 'barbeiro não consegue reenviar convites');

    // Bug reportado na UA: ativar o convite no MESMO browser onde o gestor tem sessão deixava a pessoa na conta do gestor
    $g3 = new Sessao($BASE); $g3->login(TESTE_GESTOR);
    $r = $g3->get('gestao/index.php?m=barbeiros&a=listar');
    $g3->post('gestao/index.php?m=barbeiros&a=criar', ['nome' => 'Barbeiro Convite Tres', 'email' => 'convite3.rotas@example.com', 'csrf' => Sessao::csrf($r['html'])]);
    $token3 = linkConvite($g3->get('gestao/index.php?m=barbeiros&a=listar')['html']);
    $f = $g3->get('gestao/ativar.php?t=' . $token3);
    ok(str_contains($f['html'], 'name="nova_password"'), 'o link abre no browser onde o gestor tem sessão', $f);
    $g3->post('gestao/ativar.php?t=' . $token3, ['nova_password' => 'Tres!2026x', 'confirmar_password' => 'Tres!2026x', 'csrf' => Sessao::csrf($f['html'])]);
    $r = $g3->get('gestao/login.php?ativada=1');
    ok($r['status'] === 200 && str_contains($r['html'], 'name="password"'), 'depois de ativar aparece o login (não entra na conta do gestor)', $r);
    $r = $g3->get('gestao/index.php?m=servicos&a=listar');
    ok($r['status'] === 302 && str_contains($r['local'], 'login.php'), 'a sessão do gestor foi terminada nesse browser', $r);
    ok($g3->login('convite3.rotas@example.com', 'Tres!2026x'), 'o barbeiro entra com a conta dele', $g3->ultima);
    $r = $g3->get('gestao/index.php?m=servicos&a=listar');
    ok(str_contains($r['html'], 'Página não encontrada'), 'e só com privilégios de barbeiro', $r);
}

/* ===================== Task 5: stock e pedidos ===================== */
function teste_stock_pedidos(): void {
    global $BASE, $pdo;
    // Material e bancada de teste para o barbeiro de teste (bancada_materiais tem PK composta, sem id)
    $barb = (int)$pdo->query("SELECT id FROM utilizadores WHERE email = '" . TESTE_BARBEIRO . "'")->fetchColumn();
    $pdo->prepare("INSERT INTO materiais (barbearia_id, nome, unidade, stock_geral, stock_minimo, tipo) VALUES (1, 'Material Rotas', 'un', 50, 5, 'material')")->execute();
    $mat = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO bancadas (barbearia_id, nome, barbeiro_id) VALUES (1, 'Bancada Rotas', ?)")->execute([$barb]);
    $banc = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO bancada_materiais (bancada_id, material_id, quantidade, quantidade_minima) VALUES (?, ?, 2, 1)")->execute([$banc, $mat]);
    $GLOBALS['LIMPEZA'][] = "DELETE FROM pedidos_reposicao WHERE material_id = $mat";
    $GLOBALS['LIMPEZA'][] = "DELETE FROM movimentos_stock WHERE material_id = $mat";
    $GLOBALS['LIMPEZA'][] = "DELETE FROM bancada_materiais WHERE material_id = $mat";
    $GLOBALS['LIMPEZA'][] = "DELETE FROM bancadas WHERE id = $banc";
    $GLOBALS['LIMPEZA'][] = "DELETE FROM materiais WHERE id = $mat";

    $g = new Sessao($BASE); $g->login(TESTE_GESTOR);
    $b = new Sessao($BASE); $b->login(TESTE_BARBEIRO);

    $r = $g->get('gestao/index.php?m=stock&a=listar');
    ok($r['status'] === 200 && str_contains($r['html'], 'Stock Geral') && semErrosPhp($r['html']), 'gestor: stock/listar 200', $r);
    $r = $g->get('gestao/index.php?m=pedidos&a=listar');
    ok($r['status'] === 200 && str_contains($r['html'], 'Pedidos') && semErrosPhp($r['html']), 'gestor: pedidos/listar 200', $r);
    $r = $b->get('gestao/index.php?m=stock&a=listar');
    ok($r['status'] === 200 && str_contains($r['html'], 'Minha Bancada') && str_contains($r['html'], 'Material Rotas') && semErrosPhp($r['html']), 'barbeiro: a sua bancada', $r);
    $csrfB = Sessao::csrf($r['html']);
    $r = $b->get('gestao/index.php?m=pedidos&a=listar');
    ok(str_contains($r['html'], 'Página não encontrada'), 'barbeiro: pedidos é só de gestor', $r);

    // Barbeiro não consegue transferir stock (ação de gestor) mesmo com CSRF válido
    $antes = (float)$pdo->query("SELECT stock_geral FROM materiais WHERE id = $mat")->fetchColumn();
    $r = $b->post('gestao/index.php?m=stock&a=transferir', ['material_id' => $mat, 'bancada_id' => $banc, 'quantidade' => 5, 'csrf' => $csrfB]);
    $depois = (float)$pdo->query("SELECT stock_geral FROM materiais WHERE id = $mat")->fetchColumn();
    ok($antes === $depois, 'barbeiro NÃO transfere stock', $r);

    // Barbeiro pede reposição → gestor rejeita
    $r = $b->post('gestao/index.php?m=stock&a=pedir_reposicao', ['material_id' => $mat, 'quantidade' => 3, 'csrf' => $csrfB]);
    $pedido = $pdo->query("SELECT id, estado FROM pedidos_reposicao WHERE material_id = $mat ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    ok($r['status'] === 302 && ($pedido['estado'] ?? '') === 'pendente', 'barbeiro pede reposição (pendente)', $r);
    $r = $b->get('gestao/index.php?m=stock&a=listar');
    ok(str_contains($r['html'], 'Pedido de reposição enviado'), 'mensagem do pedido aparece', $r);

    $rg = $g->get('gestao/index.php?m=pedidos&a=listar');
    $r = $g->post('gestao/index.php?m=pedidos&a=rejeitar', ['id' => (int)($pedido['id'] ?? 0), 'csrf' => Sessao::csrf($rg['html'])]);
    $estado = $pdo->query("SELECT estado FROM pedidos_reposicao WHERE id = " . (int)($pedido['id'] ?? 0))->fetchColumn();
    ok($estado === 'rejeitado' && $r['status'] === 302, 'gestor rejeita o pedido', $r);

    // Gestor transfere stock geral → bancada
    $r = $g->post('gestao/index.php?m=stock&a=transferir', ['material_id' => $mat, 'bancada_id' => $banc, 'quantidade' => 5, 'csrf' => Sessao::csrf($rg['html'])]);
    $geral = (float)$pdo->query("SELECT stock_geral FROM materiais WHERE id = $mat")->fetchColumn();
    $naBancada = (float)$pdo->query("SELECT quantidade FROM bancada_materiais WHERE bancada_id = $banc AND material_id = $mat")->fetchColumn();
    ok($geral === 45.0 && $naBancada === 7.0, 'gestor transfere 5 unidades (50→45, bancada 2→7)', $r);

    $r = $g->get("gestao/index.php?m=stock&a=listar&transferir=$mat");
    ok(str_contains($r['html'], 'Material Rotas') && semErrosPhp($r['html']), 'link Transferir abre o formulário', $r);

    // Cards: um segundo material, em falta, tem de aparecer antes do que está OK
    $pdo->prepare("INSERT INTO materiais (barbearia_id, nome, unidade, stock_geral, stock_minimo, tipo) VALUES (1, 'Material Rotas Z', 'un', 1, 5, 'material')")->execute();
    $matZ = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO bancada_materiais (bancada_id, material_id, quantidade, quantidade_minima) VALUES (?, ?, 0, 1)")->execute([$banc, $matZ]);
    array_unshift($GLOBALS['LIMPEZA'], "DELETE FROM pedidos_reposicao WHERE material_id = $matZ", "DELETE FROM bancada_materiais WHERE material_id = $matZ");
    $GLOBALS['LIMPEZA'][] = "DELETE FROM materiais WHERE id = $matZ";

    $r = $g->get('gestao/index.php?m=stock&a=listar');
    $h = $r['html'];
    ok(str_contains($h, 'class="item-card') && str_contains($h, 'Consumíveis') && semErrosPhp($h), 'stock geral: cards por categoria', $r);
    ok(strpos($h, 'Material Rotas Z') !== false && strpos($h, 'Material Rotas Z') < strpos($h, '>Material Rotas<'), 'stock geral: em falta aparece primeiro', $r);
    $r = $b->get('gestao/index.php?m=stock&a=listar');
    $h = $r['html'];
    ok(str_contains($h, 'class="item-card') && str_contains($h, 'Consumíveis') && semErrosPhp($h), 'minha bancada: cards por categoria', $r);
    ok(strpos($h, 'Material Rotas Z') !== false && strpos($h, 'Material Rotas Z') < strpos($h, '>Material Rotas<'), 'minha bancada: em falta aparece primeiro', $r);
    $r = $b->get('gestao/index.php?m=stock&a=listar&q=' . urlencode('%'));
    ok(!str_contains($r['html'], 'Material Rotas'), 'pesquisa: % é texto literal (likeSeguro)', $r);

    $r = $g->get('gestao/index.php?m=bancadas&a=listar');
    ok(str_contains($r['html'], 'class="categoria') && str_contains($r['html'], '2 itens · 1 em falta') && semErrosPhp($r['html']), 'bancadas: categoria com resumo de faltas', $r);

    $b->post('gestao/index.php?m=stock&a=pedir_reposicao', ['material_id' => $matZ, 'quantidade' => 4, 'csrf' => $csrfB]);
    $r = $g->get('gestao/index.php?m=pedidos&a=listar');
    $h = $r['html'];
    ok(str_contains($h, 'class="pedido-card') && semErrosPhp($h), 'pedidos: em cards', $r);
    $pPend = strpos($h, 'Pendentes'); $pZ = strpos($h, 'Material Rotas Z'); $pRej = strpos($h, 'Rejeitados');
    ok($pPend !== false && $pZ !== false && $pRej !== false && $pPend < $pZ && $pZ < $pRej, 'pedidos: agrupados por estado, pendentes primeiro', $r);

    foreach (['stock', 'pedidos'] as $m) {
        $r = $g->get("gestao/$m.php");
        ok($r['status'] === 302 && str_contains($r['local'], "m=$m"), "$m.php antigo redireciona", $r);
    }
}

/* ===================== Task 6: parte pública ===================== */
function teste_publico(): void {
    global $BASE;
    $s = new Sessao($BASE);
    foreach (['index.php?slug=rlbarber', 'index.php', 'index.php?m=site&a=ver&slug=rlbarber'] as $u) {
        $r = $s->get($u);
        ok($r['status'] === 200 && str_contains($r['html'], 'RLBarber') && substr_count($r['html'], '<html') === 1 && semErrosPhp($r['html']),
           "site: $u", $r);
    }
    $r = $s->get('index.php?slug=nao-existe');
    ok($r['status'] === 404 && str_contains($r['html'], 'Barbearia não encontrada'), 'slug inexistente → 404', $r);
    foreach (['?m=../config&a=db&slug=rlbarber', '?m=site&a=../../config/db&slug=rlbarber', '?m=gestao&a=index&slug=rlbarber'] as $q) {
        $r = $s->get("index.php$q");
        ok($r['status'] === 200 && str_contains($r['html'], 'RLBarber') && semErrosPhp($r['html']), "público: parâmetros inválidos $q → site", $r);
    }
    $r = $s->get('index.php?m=marcar&slug=rlbarber');
    ok($r['status'] === 200 && str_contains($r['html'], 'name="servico"') && substr_count($r['html'], '<html') === 1 && semErrosPhp($r['html']),
       'marcar/formulario 200', $r);
    $r = $s->get('index.php?m=verificar&slug=rlbarber');
    ok($r['status'] === 302, 'verificar sem marcação em curso → redireciona', $r);
    foreach (['mod/marcar/formulario.php', 'mod/verificar/formulario.php', 'mod/site/ver.php', 'mod/site/temas/classico.php'] as $f) {
        $r = $s->get($f);
        ok($r['status'] === 302 && str_contains($r['local'], 'index.php'), "acesso direto bloqueado: $f", $r);
    }
    $r = $s->get('publico/index.php?slug=rlbarber');
    ok($r['status'] === 302 && str_contains($r['local'], 'index.php?m=site') && str_contains($r['local'], 'slug=rlbarber'), 'publico/index.php antigo redireciona', $r);
    $r = $s->get('publico/marcar.php?slug=rlbarber&servico=5');
    ok($r['status'] === 302 && str_contains($r['local'], 'm=marcar') && str_contains($r['local'], 'servico=5'), 'publico/marcar.php antigo redireciona', $r);
    $r = $s->get('publico/verificar.php');
    ok($r['status'] === 302 && str_contains($r['local'], 'm=verificar'), 'publico/verificar.php antigo redireciona', $r);
    $r = $s->post('index.php?m=marcar&slug=rlbarber', ['servico' => 5, 'nome' => 'Cliente Sem Token']);
    ok(!str_contains($r['local'] ?? '', 'm=verificar'), 'POST público sem CSRF é recusado', $r);
    ok($r['status'] === 200 && str_contains($r['html'], 'A sessão expirou'), 'marcar sem CSRF mostra "A sessão expirou" (não redireciona)', $r);
}

/* ===================== Visual "tipo Apple" (efeitos, site Clássico, marcar, gestão) ===================== */
function teste_visual(): void {
    global $BASE, $pdo;
    $s = new Sessao($BASE);

    // Tarefa 1: efeitos partilhados
    $r = $s->get('assets/css/efeitos.css');
    ok($r['status'] === 200 && str_contains($r['html'], 'prefers-reduced-motion') && str_contains($r['html'], '.gradiente-animado'), 'efeitos.css existe (gradiente + reduzir movimento)', $r);
    $r = $s->get('assets/js/efeitos.js');
    ok($r['status'] === 200 && str_contains($r['html'], 'IntersectionObserver') && str_contains($r['html'], 'aria-label') && !str_contains($r['html'], 'innerHTML'), 'efeitos.js existe (palavra a palavra, sem innerHTML)', $r);

    // Tarefa 2: site Clássico com efeitos; Minimalista intacto; a cor segue o tema
    $r = $s->get('index.php?slug=rlbarber');
    $h = $r['html'];
    ok(str_contains($h, 'assets/css/efeitos.css') && str_contains($h, 'assets/js/efeitos.js') && str_contains($h, 'class="gradiente-animado"') && str_contains($h, 'data-stagger'), 'site Clássico: inclui os efeitos', $r);
    ok(str_contains($h, 'family=Inter') && !str_contains($h, 'family=Outfit') && semErrosPhp($h), 'site Clássico: texto em Inter', $r);
    $r = $s->get('index.php?slug=navalha');
    ok($r['status'] === 200 && !str_contains($r['html'], 'efeitos.css') && !str_contains($r['html'], 'gradiente-animado'), 'site Minimalista: sem efeitos', $r);

    $orig = $pdo->query("SELECT chave, valor FROM configuracoes WHERE barbearia_id = 2 AND chave IN ('tema_layout', 'tema_cor')")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($orig as $chave => $valor) {
        $GLOBALS['LIMPEZA'][] = "UPDATE configuracoes SET valor = " . $pdo->quote($valor) . " WHERE barbearia_id = 2 AND chave = " . $pdo->quote($chave);
    }
    $pdo->exec("UPDATE configuracoes SET valor = 'classico' WHERE barbearia_id = 2 AND chave = 'tema_layout'");
    $pdo->exec("UPDATE configuracoes SET valor = '#dc2626' WHERE barbearia_id = 2 AND chave = 'tema_cor'");
    $r = $s->get('index.php?slug=navalha');
    ok(str_contains($r['html'], '--destaque: #dc2626') && str_contains($r['html'], 'gradiente-animado'), 'site Clássico de outra barbearia: o destaque segue tema_cor', $r);
    foreach ($orig as $chave => $valor) {
        $pdo->prepare("UPDATE configuracoes SET valor = ? WHERE barbearia_id = 2 AND chave = ?")->execute([$valor, $chave]);
    }

    // Tarefa 3: marcar com o mesmo visual (sem efeitos)
    $r = $s->get('index.php?m=marcar&a=formulario&slug=rlbarber');
    ok(str_contains($r['html'], 'family=Inter') && str_contains($r['html'], 'border-radius: 999px') && semErrosPhp($r['html']), 'marcar: Inter e botões em pílula', $r);

    // Tarefa 4: gestão — efeitos só na entrada
    $r = $s->get('gestao/login.php');
    ok(str_contains($r['html'], 'assets/css/efeitos.css') && str_contains($r['html'], 'class="gradiente-animado"') && str_contains($r['html'], 'data-stagger'), 'login da gestão: com efeitos', $r);
    $g = new Sessao($BASE);
    $g->login(TESTE_GESTOR);
    $r = $g->get('gestao/index.php');
    $h = $r['html'];
    ok(str_contains($h, 'family=Inter') && str_contains($h, '--raio: 28px') && !str_contains($h, 'gradiente-animado') && semErrosPhp($h), 'dashboard: visual novo, sem animações', $r);
}

/* ===================== Gestão v2: menu com grupos, cabeçalho fixo, dashboard, segmentados ===================== */
function teste_gestao_v2(): void {
    global $BASE, $pdo;
    require_once __DIR__ . '/../../../config/modular.php';
    ok(function_exists('saudacaoPorHora') && saudacaoPorHora(9) === 'Bom dia' && saudacaoPorHora(14) === 'Boa tarde'
        && saudacaoPorHora(21) === 'Boa noite' && saudacaoPorHora(3) === 'Boa noite' && saudacaoPorHora(5) === 'Bom dia' && saudacaoPorHora(12) === 'Boa tarde',
        'saudacaoPorHora: manhã, tarde e noite');
    ok(function_exists('variacaoPercentual') && variacaoPercentual(110, 100) === 10 && variacaoPercentual(90, 100) === -10
        && variacaoPercentual(50, 0) === null && variacaoPercentual(0, 0) === null && variacaoPercentual(100, 300) === -67,
        'variacaoPercentual: sobe, desce e sem base');

    $g = new Sessao($BASE); $g->login(TESTE_GESTOR);
    $r = $g->get('gestao/index.php');
    $h = $r['html'];
    ok(str_contains($h, 'class="menu-grupo"') && str_contains($h, '>Negócio<') && str_contains($h, 'aria-label="Terminar sessão"') && !str_contains($h, 'btn-logout') && semErrosPhp($h), 'gestor: menu com grupos e sair no fundo', $r);
    ok(str_contains($h, 'class="topo"') && str_contains($h, 'Ver site') && str_contains($h, 'index.php?slug=rlbarber'), 'gestor: cabeçalho fixo com Ver site', $r);
    ok((bool)preg_match('/(Bom dia|Boa tarde|Boa noite), /', $h) && str_contains($h, 'class="lista"'), 'dashboard: saudação e listas agrupadas', $r);
    $pend = (int)$pdo->query("SELECT COUNT(*) FROM pedidos_reposicao WHERE barbearia_id = 1 AND estado = 'pendente'")->fetchColumn();
    ok($pend === 0 || str_contains($h, '<span class="contador">' . $pend . '</span>'), 'menu: contador de pedidos pendentes', $r);

    $r = $g->get('gestao/index.php?m=pedidos&a=listar');
    ok(str_contains($r['html'], 'class="segmentado"') && str_contains($r['html'], 'estado=pendente') && !str_contains($r['html'], '<select name="estado"'), 'pedidos: filtro segmentado', $r);
    $r = $g->get('gestao/index.php?m=stock&a=listar&q=Material');
    ok(str_contains($r['html'], 'class="segmentado"') && str_contains($r['html'], 'q=Material&amp;estado=low'), 'stock: segmentado mantém a pesquisa', $r);

    $b = new Sessao($BASE); $b->login(TESTE_BARBEIRO);
    $r = $b->get('gestao/index.php');
    ok(str_contains($r['html'], 'class="menu-grupo"') && !str_contains($r['html'], '>Negócio<') && !str_contains($r['html'], 'Fornecedores') && semErrosPhp($r['html']), 'barbeiro: menu só com os seus grupos', $r);
}

/* ===================== Definições, Perfil, avisos e escape ===================== */
function teste_definicoes_perfil(): void {
    global $BASE, $pdo;
    $ficheiro = __DIR__ . '/../../../config/formularios.php';
    ok(is_file($ficheiro), 'config/formularios.php existe');
    if (is_file($ficheiro)) {
        require_once $ficheiro;
        $base = ['nome' => 'RL', 'morada' => 'Aveiro', 'telemovel_contacto' => '+351 912 345 678', 'email_contacto' => 'geral@rl.pt',
                 'dias' => ['3', '1', '2'], 'hora_abertura' => '09:00', 'hora_fecho' => '20:00', 'intervalo_marcacoes' => '30',
                 'antecedencia_alteracao_horas' => '24', 'slogan' => 'Barba & "Top"', 'sobre' => '', 'tema_layout' => 'classico',
                 'tema_fonte' => 'Cinzel', 'tema_cor' => '#CDA47C', 'tema_fundo' => '#0a0a0a', 'tema_hero' => '', 'link_instagram' => 'https://instagram.com/rl',
                 'link_facebook' => '', 'galeria_img_1' => '', 'galeria_img_2' => '', 'galeria_img_3' => ''];
        $v = validarDefinicoes($base);
        ok($v['erro'] === null && $v['configs']['dias_funcionamento'] === '1,2,3' && $v['configs']['telemovel_contacto'] === '+351912345678'
            && $v['configs']['tema_cor'] === '#cda47c' && $v['configs']['slogan'] === 'Barba & "Top"', 'validarDefinicoes: aceita e normaliza', null);
        $maus = [
            'tema_cor' => 'red', 'hora_fecho' => '08:00', 'dias' => [], 'email_contacto' => 'x@', 'intervalo_marcacoes' => '17',
            'link_facebook' => 'javascript:alert(1)', 'antecedencia_alteracao_horas' => '200', 'nome' => '', 'telemovel_contacto' => '12ab',
            'tema_layout' => 'outro', 'tema_fonte' => 'Comic Sans',
        ];
        foreach ($maus as $campo => $valor) {
            $r = validarDefinicoes(array_merge($base, [$campo => $valor]));
            ok(is_string($r['erro']) && $r['erro'] !== '', "validarDefinicoes: recusa $campo inválido");
        }
        ok(validarDefinicoes(array_merge($base, ['dias' => ['9']]))['erro'] !== null, 'validarDefinicoes: recusa dia fora de 1–7');

        $p = validarPerfil(['nome' => 'Rui', 'telefone' => '912 345 678', 'foto_url' => 'uploads/barbeiros/a.png', 'especialidades' => 'Barba', 'bio' => '', 'instagram' => ''], true);
        ok($p['erro'] === null && $p['dados']['telefone'] === '912345678' && $p['dados']['especialidades'] === 'Barba', 'validarPerfil: barbeiro válido');
        $g = validarPerfil(['nome' => 'Ana', 'telefone' => '', 'foto_url' => '', 'especialidades' => 'X', 'bio' => 'Y', 'instagram' => 'https://i.com/a'], false);
        ok($g['erro'] === null && !array_key_exists('especialidades', $g['dados']) && !array_key_exists('bio', $g['dados']), 'validarPerfil: gestor sem campos públicos');
        foreach ([['nome' => 'A'], ['telefone' => 'abc'], ['foto_url' => 'javascript:x'], ['instagram' => 'ftp://x']] as $mau) {
            $r = validarPerfil(array_merge(['nome' => 'Rui', 'telefone' => '', 'foto_url' => '', 'especialidades' => '', 'bio' => '', 'instagram' => ''], $mau), true);
            ok($r['erro'] !== null, 'validarPerfil: recusa ' . key($mau) . ' inválido');
        }
    }

    // Guardar o estado da barbearia 1 para repor no fim (configurações e nome/morada)
    $cfgOrig = $pdo->query("SELECT chave, valor FROM configuracoes WHERE barbearia_id = 1")->fetchAll(PDO::FETCH_KEY_PAIR);
    $barbOrig = $pdo->query("SELECT nome, morada FROM barbearias WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $GLOBALS['LIMPEZA'][] = "DELETE FROM configuracoes WHERE barbearia_id = 1";
    foreach ($cfgOrig as $chave => $valor) {
        $GLOBALS['LIMPEZA'][] = "INSERT INTO configuracoes (barbearia_id, chave, valor) VALUES (1, " . $pdo->quote($chave) . ", " . $pdo->quote($valor) . ")";
    }
    $GLOBALS['LIMPEZA'][] = "UPDATE barbearias SET nome = " . $pdo->quote($barbOrig['nome']) . ", morada = " . $pdo->quote($barbOrig['morada']) . " WHERE id = 1";

    // Escape: o texto aparece uma só vez escapado e o HTML nunca é interpretado
    $s = new Sessao($BASE);
    $pdo->exec("UPDATE configuracoes SET valor = 'Barba & Cabelo \"Top\"' WHERE barbearia_id = 1 AND chave = 'slogan'");
    $r = $s->get('index.php?slug=rlbarber');
    ok(str_contains($r['html'], 'Barba &amp; Cabelo &quot;Top&quot;') && !str_contains($r['html'], '&amp;amp;'), 'site: slogan escapado uma só vez', $r);
    $pdo->exec("UPDATE configuracoes SET valor = '<script>alert(1)</script>' WHERE barbearia_id = 1 AND chave = 'slogan'");
    $r = $s->get('index.php?slug=rlbarber');
    ok(!str_contains($r['html'], '<script>alert(1)'), 'site: HTML no slogan não é interpretado', $r);

    // Definições: campos novos, interruptores, validação no servidor e aviso
    $g = new Sessao($BASE); $g->login(TESTE_GESTOR);
    $r = $g->get('gestao/index.php?m=definicoes&a=editar');
    $h = $r['html'];
    ok(str_contains($h, 'name="telemovel_contacto"') && str_contains($h, 'name="email_contacto"') && str_contains($h, 'name="dias[]"')
        && str_contains($h, 'class="interruptor"') && str_contains($h, 'name="intervalo_marcacoes"') && semErrosPhp($h), 'definições: campos completos com interruptores', $r);
    $csrf = Sessao::csrf($h);
    $post = array_merge($base ?? [], ['csrf' => $csrf, 'nome' => (string)$barbOrig['nome'], 'morada' => (string)$barbOrig['morada'], 'slogan' => 'Teste', 'dias' => ['1', '2', '3', '4', '5']]);
    $corAntes = $pdo->query("SELECT valor FROM configuracoes WHERE barbearia_id = 1 AND chave = 'tema_cor'")->fetchColumn();
    $g->post('gestao/index.php?m=definicoes&a=guardar', array_merge($post, ['tema_cor' => 'red']));
    $corDepois = $pdo->query("SELECT valor FROM configuracoes WHERE barbearia_id = 1 AND chave = 'tema_cor'")->fetchColumn();
    $r = $g->get('gestao/index.php?m=definicoes&a=editar');
    ok($corAntes === $corDepois, 'definições: a cor enviada à mão é ignorada (a aparência é só do administrador)', $r);
    $emailAntes = $pdo->query("SELECT valor FROM configuracoes WHERE barbearia_id = 1 AND chave = 'email_contacto'")->fetchColumn();
    $g->post('gestao/index.php?m=definicoes&a=guardar', array_merge($post, ['email_contacto' => 'nao-e-email']));
    $r = $g->get('gestao/index.php?m=definicoes&a=editar');
    ok($emailAntes === $pdo->query("SELECT valor FROM configuracoes WHERE barbearia_id = 1 AND chave = 'email_contacto'")->fetchColumn()
        && str_contains($r['html'], 'class="toasts"') && str_contains($r['html'], 'role="status"') && str_contains($r['html'], 'O email de contacto não é válido'),
        'definições: email inválido recusado, com aviso', $r);
    $g->post('gestao/index.php?m=definicoes&a=guardar', $post);
    $dias = $pdo->query("SELECT valor FROM configuracoes WHERE barbearia_id = 1 AND chave = 'dias_funcionamento'")->fetchColumn();
    $intv = $pdo->query("SELECT valor FROM configuracoes WHERE barbearia_id = 1 AND chave = 'intervalo_marcacoes'")->fetchColumn();
    ok($dias === '1,2,3,4,5' && $intv === '30', 'definições: dias e intervalo guardados');

    // Perfil: o gestor não tem campos públicos; o barbeiro tem; telefone guardado
    $r = $g->get('gestao/index.php?m=perfil&a=editar');
    ok(str_contains($r['html'], 'name="telefone"') && !str_contains($r['html'], 'name="especialidades"') && str_contains($r['html'], 'class="interruptor"') && semErrosPhp($r['html']), 'perfil do gestor: sem campos públicos, com telefone', $r);
    $g->post('gestao/index.php?m=perfil&a=guardar', ['csrf' => Sessao::csrf($r['html']), 'nome' => 'Gestor Teste', 'telefone' => '912 000 111', 'foto_url' => '']);
    $tel = $pdo->query("SELECT telefone FROM utilizadores WHERE email = '" . TESTE_GESTOR . "'")->fetchColumn();
    ok($tel === '912000111', 'perfil: telefone guardado sem espaços');
    $b = new Sessao($BASE); $b->login(TESTE_BARBEIRO);
    $r = $b->get('gestao/index.php?m=perfil&a=editar');
    ok(str_contains($r['html'], 'name="especialidades"') && str_contains($r['html'], 'Equipa'), 'perfil do barbeiro: perfil público do site', $r);
}

/* ===================== Imagens do site (dispositivo ou ligação) e aparência fora das Definições ===================== */
function teste_imagens_site(): void {
    global $BASE, $pdo;
    require_once __DIR__ . '/../../../config/formularios.php';
    $base = ['nome' => 'RL', 'morada' => 'Aveiro', 'telemovel_contacto' => '', 'email_contacto' => '', 'dias' => ['1'], 'hora_abertura' => '09:00',
             'hora_fecho' => '20:00', 'intervalo_marcacoes' => '15', 'antecedencia_alteracao_horas' => '24', 'slogan' => '', 'sobre' => '',
             'tema_layout' => 'classico', 'tema_fonte' => 'Cinzel', 'tema_cor' => '#cda47c', 'tema_fundo' => '#0a0a0a', 'tema_hero' => '',
             'link_instagram' => '', 'link_facebook' => '', 'galeria_img_1' => '', 'galeria_img_2' => '', 'galeria_img_3' => ''];
    ok(validarDefinicoes(array_merge($base, ['tema_hero' => 'uploads/barbearias/1/hero_1.jpg']), 1)['erro'] === null, 'validarDefinicoes: aceita imagem enviada da própria barbearia');
    ok(validarDefinicoes(array_merge($base, ['tema_hero' => 'uploads/barbearias/2/hero_1.jpg']), 1)['erro'] !== null, 'validarDefinicoes: recusa imagem de outra barbearia');
    ok(validarDefinicoes(array_merge($base, ['galeria_img_1' => 'uploads/barbearias/1/../../config/db.php']), 1)['erro'] !== null, 'validarDefinicoes: recusa caminho com ..');
    ok(validarDefinicoes(array_merge($base, ['link_instagram' => 'uploads/barbearias/1/a.jpg']), 1)['erro'] !== null, 'validarDefinicoes: Instagram só aceita ligação');

    // Guardar o estado da barbearia 1 para repor no fim. Vai para o INÍCIO da limpeza: um teste anterior já pode ter
    // mexido nas configurações, e a reposição dele (com o estado verdadeiro) tem de ser a última a correr.
    $cfgOrig = $pdo->query("SELECT chave, valor FROM configuracoes WHERE barbearia_id = 1")->fetchAll(PDO::FETCH_KEY_PAIR);
    $restauro = ["DELETE FROM configuracoes WHERE barbearia_id = 1"];
    foreach ($cfgOrig as $chave => $valor) {
        $restauro[] = "INSERT INTO configuracoes (barbearia_id, chave, valor) VALUES (1, " . $pdo->quote($chave) . ", " . $pdo->quote($valor) . ")";
    }
    array_splice($GLOBALS['LIMPEZA'], 0, 0, $restauro);
    $barbOrig = $pdo->query("SELECT nome, morada FROM barbearias WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $valorCfg = fn(string $k) => $pdo->query("SELECT valor FROM configuracoes WHERE barbearia_id = 1 AND chave = " . $pdo->quote($k))->fetchColumn();

    $g = new Sessao($BASE); $g->login(TESTE_GESTOR);
    $r = $g->get('gestao/index.php?m=definicoes&a=editar');
    $h = $r['html'];
    ok(!str_contains($h, 'name="tema_cor"') && !str_contains($h, 'name="tema_layout"') && !str_contains($h, 'name="tema_fonte"') && !str_contains($h, 'name="tema_fundo"'),
       'definições: sem a aparência do site', $r);
    ok(str_contains($h, 'enctype="multipart/form-data"') && str_contains($h, 'name="galeria_img_2_ficheiro"') && str_contains($h, 'name="tema_hero_ficheiro"'),
       'definições: imagens por ficheiro ou ligação', $r);

    $form = ['csrf' => Sessao::csrf($h), 'nome' => (string)$barbOrig['nome'], 'morada' => (string)$barbOrig['morada'], 'dias_enviados' => '1', 'dias' => ['1', '2', '3'],
             'hora_abertura' => '09:00', 'hora_fecho' => '20:00', 'intervalo_marcacoes' => '15', 'antecedencia_alteracao_horas' => '24',
             'telemovel_contacto' => '', 'email_contacto' => ''];
    $layoutAntes = $valorCfg('tema_layout');
    $g->post('gestao/index.php?m=definicoes&a=guardar', $form + ['tema_layout' => $layoutAntes === 'classico' ? 'minimalista' : 'classico', 'tema_fonte' => 'Montserrat']);
    ok($valorCfg('tema_layout') === $layoutAntes && $valorCfg('tema_fonte') === ($cfgOrig['tema_fonte'] ?? false), 'definições: layout e fonte enviados à mão são ignorados');

    // Envio de uma imagem PNG verdadeira (1x1) para a galeria 2
    $png = tempnam(sys_get_temp_dir(), 'bf') . '.png';
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $g->post('gestao/index.php?m=definicoes&a=guardar', $form + ['galeria_img_2' => '', 'galeria_img_2_ficheiro' => new CURLFile($png, 'image/png', 'foto.png')]);
    $caminho = (string)$valorCfg('galeria_img_2');
    $ficheiro = __DIR__ . '/../../../' . $caminho;
    ok(str_starts_with($caminho, 'uploads/barbearias/1/') && is_file($ficheiro), 'galeria: fotografia do dispositivo guardada na pasta da barbearia');
    $r = (new Sessao($BASE))->get('index.php?slug=rlbarber');
    ok($caminho !== '' && str_contains($r['html'], $caminho), 'site: mostra a fotografia enviada', $r);

    // Um ficheiro de texto com extensão .jpg é recusado
    $falso = tempnam(sys_get_temp_dir(), 'bf') . '.jpg';
    file_put_contents($falso, '<?php echo "ola"; ?>');
    $g->post('gestao/index.php?m=definicoes&a=guardar', $form + ['tema_hero_ficheiro' => new CURLFile($falso, 'image/jpeg', 'x.jpg')]);
    $r = $g->get('gestao/index.php?m=definicoes&a=editar');
    ok($valorCfg('tema_hero') === ($cfgOrig['tema_hero'] ?? false) && str_contains($r['html'], 'JPG, PNG ou WEBP'), 'imagem principal: ficheiro que não é imagem é recusado', $r);

    // Remover a imagem apaga também o ficheiro
    $g->post('gestao/index.php?m=definicoes&a=guardar', $form + ['remover' => ['galeria_img_2']]);
    ok($valorCfg('galeria_img_2') === '' && !is_file($ficheiro), 'galeria: remover limpa a imagem e apaga o ficheiro');
    @unlink($png); @unlink($falso);
    if (is_file($ficheiro)) @unlink($ficheiro);
}

/* ===================== Reforços de segurança: sessões antigas e limite de códigos ===================== */
function teste_reforcos_seguranca(): void {
    global $BASE, $pdo;
    $repor = fn() => $pdo->prepare("UPDATE utilizadores SET password_hash = ? WHERE email = ?")->execute([password_hash(TESTE_PASSWORD, PASSWORD_DEFAULT), TESTE_GESTOR]);
    $apagarCodigos = fn() => $pdo->exec("DELETE cs FROM codigos_seguranca cs JOIN utilizadores u ON u.id = cs.utilizador_id WHERE u.email = '" . TESTE_GESTOR . "'");
    try {
        $apagarCodigos();
        // Duas sessões do mesmo gestor (ex.: PC e telemóvel); muda a senha numa delas
        $g = new Sessao($BASE); $g->login(TESTE_GESTOR);
        $h = new Sessao($BASE); $h->login(TESTE_GESTOR);
        $r = $g->get('gestao/index.php?m=perfil&a=editar');
        $csrf = Sessao::csrf($r['html']);
        $codigo = pedirCodigoSenha($g, $csrf);
        $g->post('gestao/index.php?m=perfil&a=alterar_password', ['codigo' => $codigo, 'nova_password' => 'Nova!2026x', 'confirmar_password' => 'Nova!2026x', 'csrf' => $csrf]);
        $rg = $g->get('gestao/index.php?m=dashboard&a=ver');
        $rh = $h->get('gestao/index.php?m=dashboard&a=ver');
        ok($rg['status'] === 200, 'quem muda a senha continua com sessão', $rg);
        ok($rh['status'] === 302 && str_contains($rh['local'], 'login.php'), 'a outra sessão cai depois de mudar a senha', $rh);

        // Conta desativada perde a sessão no pedido seguinte
        $pdo->prepare("UPDATE utilizadores SET ativo = 0 WHERE email = ?")->execute([TESTE_GESTOR]);
        $rd = $g->get('gestao/index.php?m=dashboard&a=ver');
        $pdo->prepare("UPDATE utilizadores SET ativo = 1 WHERE email = ?")->execute([TESTE_GESTOR]);
        ok($rd['status'] === 302 && str_contains($rd['local'], 'login.php'), 'conta desativada perde a sessão', $rd);

        // Limite: no máximo 3 códigos em 15 minutos
        $apagarCodigos();
        $s = new Sessao($BASE); $s->login(TESTE_GESTOR, 'Nova!2026x');
        $r = $s->get('gestao/index.php?m=perfil&a=editar');
        $csrf = Sessao::csrf($r['html']);
        for ($i = 0; $i < 4; $i++) $s->post('gestao/index.php?m=perfil&a=enviar_codigo', ['csrf' => $csrf]);
        $r = $s->get('gestao/index.php?m=perfil&a=editar');
        $n = (int)$pdo->query("SELECT COUNT(*) FROM codigos_seguranca cs JOIN utilizadores u ON u.id = cs.utilizador_id WHERE u.email = '" . TESTE_GESTOR . "'")->fetchColumn();
        ok($n === 3 && str_contains($r['html'], 'Pediste demasiados códigos'), '"Enviar código" fica limitado a 3 em 15 min', $r);

        $apagarCodigos();
        for ($i = 0; $i < 4; $i++) {
            $a = new Sessao($BASE);
            $f = $a->get('gestao/recuperar.php');
            $a->post('gestao/recuperar.php', ['email' => TESTE_GESTOR, 'csrf' => Sessao::csrf($f['html'])]);
        }
        $n = (int)$pdo->query("SELECT COUNT(*) FROM codigos_seguranca cs JOIN utilizadores u ON u.id = cs.utilizador_id WHERE u.email = '" . TESTE_GESTOR . "' AND cs.finalidade = 'recuperar_password'")->fetchColumn();
        ok($n === 3, 'recuperar a senha também fica limitado a 3 códigos em 15 min');
    } finally {
        $repor();
        $apagarCodigos();
        $pdo->exec("DELETE FROM tentativas_login WHERE email = '" . TESTE_GESTOR . "'");
    }
}

/* ===================== Cancelar uma marcação pelo link do email ===================== */
function teste_cancelar_email(): void {
    global $BASE, $pdo;
    require_once __DIR__ . '/../../../config/emails_marcacao.php';
    $id  = criarMarcacaoTeste($pdo);
    $cli = (int)$pdo->query("SELECT cliente_id FROM marcacoes WHERE id = $id")->fetchColumn();
    $pdo->exec("UPDATE marcacoes SET inicio = NOW() + INTERVAL 3 DAY, fim = NOW() + INTERVAL 3 DAY + INTERVAL 30 MINUTE WHERE id = $id");
    $tok = tokenCancelar($id, $cli);
    $url = "index.php?slug=rlbarber&m=cancelar&a=formulario&id=$id&t=$tok";
    ok($tok !== '' && str_contains(linkCancelar('rlbarber', $id, $cli, ['url_site' => rtrim($BASE, '/')]), "m=cancelar&a=formulario&id=$id&t=$tok"), 'link de cancelar com token');

    $s = new Sessao($BASE);
    $r = $s->get("index.php?slug=rlbarber&m=cancelar&a=formulario&id=$id&t=" . str_repeat('0', 64));
    ok(!str_contains($r['html'], 'name="acao" value="cancelar"') && str_contains($r['html'], 'Link inválido'), 'token errado: não mostra o botão de cancelar', $r);
    $r = $s->get("index.php?slug=navalha&m=cancelar&a=formulario&id=$id&t=$tok");
    ok(str_contains($r['html'], 'Link inválido'), 'outra barbearia: link inválido', $r);

    $r = $s->get($url);
    ok($r['status'] === 200 && str_contains($r['html'], 'name="acao" value="cancelar"') && semErrosPhp($r['html']), 'link certo mostra a marcação e o botão', $r);
    $s->post($url, ['acao' => 'cancelar', 'csrf' => 'errado']);
    ok(estadoMarcacao($pdo, $id) === 'confirmada', 'sem CSRF não cancela');
    $r = $s->post($url, ['acao' => 'cancelar', 'csrf' => Sessao::csrf($r['html'])]);
    ok(estadoMarcacao($pdo, $id) === 'cancelada' && str_contains($r['html'], 'Marcação cancelada'), 'com o link e o CSRF cancela', $r);
    $r = $s->get($url);
    ok(!str_contains($r['html'], 'name="acao" value="cancelar"') && str_contains($r['html'], 'já não está ativa'), 'depois de cancelada, o link já não cancela', $r);

    // Dentro do prazo da barbearia (menos de 24 h) não se cancela online
    $id2  = criarMarcacaoTeste($pdo);
    $pdo->exec("UPDATE marcacoes SET inicio = NOW() + INTERVAL 2 HOUR, fim = NOW() + INTERVAL 150 MINUTE WHERE id = $id2");
    $url2 = "index.php?slug=rlbarber&m=cancelar&a=formulario&id=$id2&t=" . tokenCancelar($id2, $cli);
    $r = $s->get($url2);
    $r = $s->post($url2, ['acao' => 'cancelar', 'csrf' => Sessao::csrf($r['html'])]);
    ok(estadoMarcacao($pdo, $id2) === 'confirmada' && str_contains($r['html'], 'Contacta a barbearia'), 'a menos de 24 h não cancela e manda contactar', $r);
}

/* ===================== Cabeçalhos de segurança ===================== */
function teste_cabecalhos(): void {
    global $BASE;
    $tem = fn(array $r, string $nome, string $valor): bool =>
        preg_match('/^' . preg_quote($nome, '/') . ':(.*)$/mi', $r['cab'], $m) === 1 && str_contains($m[1], $valor);

    $gestor = new Sessao($BASE);
    $gestor->login(TESTE_GESTOR);
    $s = new Sessao($BASE);
    foreach ([
        'site' => $s->get('index.php?slug=rlbarber'), 'marcar' => $s->get('index.php?m=marcar&slug=rlbarber'),
        'página não encontrada' => $s->get('index.php?slug=nao-existe'), 'login' => $s->get('gestao/login.php'),
        'recuperar' => $s->get('gestao/recuperar.php'), 'ativar' => $s->get('gestao/ativar.php'),
        'gestão' => $gestor->get('gestao/index.php'),
    ] as $nome => $r) {
        ok($tem($r, 'X-Frame-Options', 'DENY') && $tem($r, 'Content-Security-Policy', "frame-ancestors 'none'"), "$nome: não pode ser aberta dentro de outro site", $r);
        ok($tem($r, 'X-Content-Type-Options', 'nosniff') && $tem($r, 'Referrer-Policy', 'strict-origin-when-cross-origin')
            && $tem($r, 'Permissions-Policy', 'camera=()'), "$nome: nosniff, Referrer-Policy e Permissions-Policy", $r);
        ok($tem($r, 'Content-Security-Policy', "default-src 'self'") && $tem($r, 'Content-Security-Policy', "object-src 'none'"), "$nome: só carrega recursos permitidos", $r);
        ok(stripos($r['cab'], 'X-Powered-By') === false, "$nome: não mostra a versão do PHP", $r);
    }
    foreach (['barbearias/rlbarber', 'nao/existe'] as $rota) {
        $r = $s->get('api/v1/index.php?r=' . $rota);
        ok($tem($r, 'X-Content-Type-Options', 'nosniff') && $tem($r, 'Content-Security-Policy', "default-src 'none'")
            && stripos($r['cab'], 'X-Powered-By') === false, "API $rota: cabeçalhos de segurança", $r);
        ok($tem($r, 'Access-Control-Allow-Origin', '*') && $tem($r, 'Content-Type', 'application/json'), "API $rota: mantém o CORS e o JSON", $r);
    }
}

/* ===================== Fotos da equipa no site ===================== */
function teste_fotos_equipa(): void {
    global $BASE, $pdo;
    $layout = $pdo->query("SELECT valor FROM configuracoes WHERE barbearia_id = 1 AND chave = 'tema_layout'")->fetchColumn();
    $GLOBALS['LIMPEZA'][] = "UPDATE configuracoes SET valor = " . $pdo->quote((string)$layout) . " WHERE barbearia_id = 1 AND chave = 'tema_layout'";
    $foto = $pdo->prepare("UPDATE utilizadores SET foto_url = ? WHERE email = '" . TESTE_BARBEIRO . "' AND barbearia_id = 1");
    $s = new Sessao($BASE);
    $casos = [
        'uploads/barbeiros/teste_foto.jpg'    => 'uploads/barbeiros/teste_foto.jpg',
        '../uploads/barbeiros/teste_foto.jpg' => 'uploads/barbeiros/teste_foto.jpg',
        'https://example.com/teste_foto.jpg'  => 'https://example.com/teste_foto.jpg',
    ];
    foreach (['classico' => 'avatar-img', 'minimalista' => 'class="foto"'] as $tema => $marca) {
        $pdo->prepare("UPDATE configuracoes SET valor = ? WHERE barbearia_id = 1 AND chave = 'tema_layout'")->execute([$tema]);
        foreach ($casos as $guardada => $esperada) {
            $foto->execute([$guardada]);
            $r = $s->get('index.php?slug=rlbarber');
            ok(str_contains($r['html'], $marca) && str_contains($r['html'], 'src="' . $esperada . '"') && semErrosPhp($r['html']), "tema $tema: a foto $guardada aponta para $esperada", $r);
        }
    }
    $foto->execute([null]);
    $pdo->prepare("UPDATE configuracoes SET valor = ? WHERE barbearia_id = 1 AND chave = 'tema_layout'")->execute([$layout]);
}

/* ===================== Testes só na linha de comandos ===================== */
function teste_testes_so_cli(): void {
    global $BASE;
    // Pela web só se pede o _sessao.php: os outros mexeriam na BD se o guarda falhasse.
    $r = (new Sessao($BASE))->get('api/v1/tests/_sessao.php');
    ok($r['status'] === 404, 'testes: pelo browser respondem 404', $r);
    foreach (glob(__DIR__ . '/*.php') as $f) {
        $codigo = (string)preg_replace('#^\s*//.*$#m', '', (string)file_get_contents($f));
        ok(preg_match('/^<\?php\s+declare\(strict_types=1\);\s+if \(PHP_SAPI !== \'cli\'\) \{ http_response_code\(404\); exit; \}/', $codigo) === 1,
            'testes: ' . basename($f) . ' só corre na linha de comandos');
    }
}

/* ===================== Execução ===================== */
try {
    criarUtilizadoresTeste($pdo);
    foreach (['teste_modular_helpers', 'teste_gestao_base', 'teste_agenda_perfil', 'teste_modulos_gestor',
              'teste_stock_pedidos', 'teste_publico', 'teste_pesquisa_agenda', 'teste_login_seguro', 'teste_2fa_perfil', 'teste_senha_com_codigo', 'teste_convite_barbeiro', 'teste_barbeiros_2fa', 'teste_revisao_seguranca', 'teste_auditoria_privilegios', 'teste_cookie_sessao', 'teste_visual', 'teste_gestao_v2', 'teste_definicoes_perfil', 'teste_imagens_site', 'teste_reforcos_seguranca', 'teste_cancelar_email', 'teste_cabecalhos', 'teste_fotos_equipa', 'teste_testes_so_cli'] as $t) {
        if (function_exists($t)) { echo "--- $t\n"; $t(); }
    }
} finally {
    if (function_exists('limparDadosTeste')) limparDadosTeste($pdo);
    apagarUtilizadoresTeste($pdo);
}
echo "\n$TOTAL testes, $FALHAS falhas\n";
exit($FALHAS > 0 ? 1 : 0);
