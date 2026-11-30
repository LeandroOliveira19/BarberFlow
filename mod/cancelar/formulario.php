<?php
declare(strict_types=1);
// Cancelar uma marcação pelo link do email (GET mostra a marcação; POST cancela).
if (count(get_included_files()) === 1) { header('Location: ../../index.php'); exit; }

require_once __DIR__ . '/../../config/reservas.php';
require_once __DIR__ . '/../../config/emails_marcacao.php';

$bid      = (int)$barbearia['id'];
$cfg      = configBarbearia($pdo, $bid);
$corPri   = corHex($cfg['tema_cor']   ?? '', '#cda47c');
$corFundo = corHex($cfg['tema_fundo'] ?? '', '#0a0a0a');
$telefone = (string)($cfg['telemovel_contacto'] ?? '');
$linkSite = 'index.php?slug=' . rawurlencode($barbearia['slug']);

$id    = (int)($_GET['id'] ?? 0);
$token = (string)($_GET['t'] ?? '');

// Só da barbearia deste endereço e com o token certo
$st = $pdo->prepare(
    "SELECT m.id, m.cliente_id, m.barbearia_id, m.inicio, m.estado, s.nome AS servico, u.nome AS barbeiro
     FROM marcacoes m
     JOIN servicos s     ON s.id = m.servico_id  AND s.barbearia_id = m.barbearia_id
     JOIN utilizadores u ON u.id = m.barbeiro_id AND u.barbearia_id = m.barbearia_id
     WHERE m.id = ? AND m.barbearia_id = ?"
);
$st->execute([$id, $bid]);
$m = $st->fetch(PDO::FETCH_ASSOC) ?: null;
if ($m && !tokenCancelarValido($token, (int)$m['id'], (int)$m['cliente_id'])) $m = null;

$erro = '';
$cancelada = false;
if ($m && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'cancelar') {
    if (!$csrfValido) {
        $erro = 'A sessão expirou. Recarrega a página e tenta de novo.';
    } else {
        try {
            cancelarMarcacaoCliente($pdo, $m, 'pelo email');
            avisarBarbeiroCancelamento($pdo, (int)$m['id']);
            $cancelada = true;
            $m['estado'] = 'cancelada';
        } catch (ReservaErro $e) {
            $erro = $e->getMessage();
        } catch (Throwable $e) {
            error_log('[BarberFlow] cancelar pelo email: ' . $e->getMessage());
            $erro = 'Não foi possível cancelar. Tenta de novo.';
        }
    }
}

$quando = '';
if ($m) {
    $inicio = new DateTime((string)$m['inicio']);
    $quando = dataExtenso($inicio) . ' às ' . $inicio->format('H:i');
}
?>
<?php ob_start(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cancelar marcação — <?= e($barbearia['nome']) ?></title>
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="<?= e($corFundo) ?>">
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@600;700&family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        :root { --bg: <?= e($corFundo) ?>; --primary: <?= e($corPri) ?>; --text: #f5f5f7; --muted: #86868b; --card: rgba(255,255,255,0.05); --border: rgba(255,255,255,0.08); }
        body { font-family: 'Inter', system-ui, sans-serif; background: var(--bg); color: var(--text); line-height: 1.6; min-height: 100vh; -webkit-font-smoothing: antialiased; }
        :focus-visible { outline: 2px solid var(--primary); outline-offset: 3px; }
        .topo { padding: 1.3rem 5%; display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border); }
        .topo a { text-decoration: none; }
        .logo { font-family: 'Cinzel', serif; font-size: 1.3rem; font-weight: 700; color: var(--primary); letter-spacing: 0.06em; }
        .voltar { color: var(--muted); font-size: 0.9rem; }
        main { max-width: 560px; margin: 0 auto; padding: 3rem 5% 5rem; }
        h1 { font-family: 'Cinzel', serif; font-size: clamp(1.6rem, 5vw, 2.1rem); margin-bottom: 0.5rem; }
        .sub { color: var(--muted); margin-bottom: 1.8rem; }
        dl { margin: 0 0 1.6rem; background: var(--card); border: 1px solid var(--border); border-radius: 20px; padding: 1.2rem 1.4rem; }
        dt { color: var(--muted); font-size: 0.82rem; }
        dd { margin-bottom: 0.8rem; }
        dd:last-child { margin-bottom: 0; }
        .btn { display: block; width: 100%; background: transparent; color: #fca5a5; border: 1px solid rgba(248,113,113,0.6); border-radius: 999px; padding: 0.85rem 1.6rem; font: inherit; font-weight: 500; cursor: pointer; text-align: center; text-decoration: none; transition: 0.3s; }
        .btn:hover { background: rgba(248,113,113,0.12); }
        .btn-site { color: var(--primary); border-color: var(--primary); margin-top: 1rem; }
        .btn-site:hover { background: var(--primary); color: var(--bg); }
        .aviso { border-radius: 14px; padding: 0.9rem 1.1rem; margin-bottom: 1.2rem; font-size: 0.95rem; background: rgba(248,113,113,0.1); border: 1px solid rgba(248,113,113,0.4); color: #fca5a5; }
    </style>
<?php $CABECALHO = (string)ob_get_clean(); ?>
    <div class="topo">
        <a href="<?= e($linkSite) ?>" class="logo"><?= e($barbearia['nome']) ?></a>
        <a href="<?= e($linkSite) ?>" class="voltar">← Voltar ao site</a>
    </div>

    <main>
    <?php if (!$m): ?>
        <h1>Link inválido</h1>
        <p class="sub">Este link não corresponde a nenhuma marcação. Confirma o email que recebeste<?= $telefone ? ' ou contacta a barbearia (' . e($telefone) . ')' : '' ?>.</p>
        <a class="btn btn-site" href="<?= e($linkSite) ?>">Voltar ao site</a>

    <?php elseif ($cancelada): ?>
        <h1>Marcação cancelada</h1>
        <p class="sub">O horário de <?= e($quando) ?> ficou livre. Obrigado por avisares.</p>
        <a class="btn btn-site" href="<?= e(urlModulo('marcar', 'formulario', ['slug' => $barbearia['slug']])) ?>">Fazer nova marcação</a>

    <?php elseif ($m['estado'] !== 'confirmada'): ?>
        <h1>Esta marcação já não está ativa</h1>
        <p class="sub">Já foi cancelada ou já passou.</p>
        <a class="btn btn-site" href="<?= e($linkSite) ?>">Voltar ao site</a>

    <?php else: ?>
        <h1>Cancelar marcação</h1>
        <p class="sub">Confirma se queres mesmo cancelar.</p>
        <dl>
            <dt>Serviço</dt><dd><?= e($m['servico']) ?> com <?= e($m['barbeiro']) ?></dd>
            <dt>Quando</dt><dd><?= e($quando) ?></dd>
        </dl>
        <?php if ($erro): ?><div class="aviso" role="alert"><?= e($erro) ?></div><?php endif; ?>
        <form method="post" action="<?= e(urlModulo('cancelar', 'formulario', ['slug' => $barbearia['slug'], 'id' => $id, 't' => $token])) ?>">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <button class="btn" type="submit" name="acao" value="cancelar">Cancelar marcação</button>
        </form>
        <a class="btn btn-site" href="<?= e($linkSite) ?>">Manter a marcação</a>
    <?php endif; ?>
    </main>
