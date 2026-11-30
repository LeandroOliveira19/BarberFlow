<?php
declare(strict_types=1);

/*
 * Emails das marcações: confirmação (com link para cancelar) e lembrete no dia anterior.
 * Não há cron na UA: os lembretes são verificados quando alguém usa o site, a app ou a gestão
 * (no máximo de 10 em 10 minutos por barbearia).
 */

require_once __DIR__ . '/mailer_contas.php';
require_once __DIR__ . '/marcacoes.php';
require_once __DIR__ . '/../objects/Configuracao.php';

const LEMBRETE_INTERVALO_S = 600;   // verificar no máximo de 10 em 10 minutos
const LEMBRETE_MAX_POR_VEZ = 5;

/** Token do link de cancelar (HMAC do id e do cliente com o segredo da API); '' se não houver segredo. */
function tokenCancelar(int $id, int $clienteId): string {
    $cred = require __DIR__ . '/credenciais.php';
    $segredo = (string)($cred['api_segredo'] ?? '');
    if (!preg_match('/^[0-9a-f]{64}$/', $segredo)) return '';
    return hash_hmac('sha256', "cancelar|$id|$clienteId", $segredo);
}

function tokenCancelarValido(string $token, int $id, int $clienteId): bool {
    $certo = tokenCancelar($id, $clienteId);
    return $certo !== '' && hash_equals($certo, $token);
}

/** Endereço da raiz do site (funciona a partir do site, da API ou da gestão). */
function urlRaizSite(): string {
    $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    $host  = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $dir   = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
    $dir   = (string)preg_replace('#/(api/v1|gestao)$#', '', $dir);
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

function linkCancelar(string $slug, int $id, int $clienteId): string {
    $token = tokenCancelar($id, $clienteId);
    if ($token === '') return '';
    return urlRaizSite() . '/index.php?slug=' . rawurlencode($slug) . "&m=cancelar&a=formulario&id=$id&t=$token";
}

/** Dados de uma marcação para o email (null se não existir). */
function dadosEmailMarcacao(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare(
        "SELECT m.id, m.cliente_id, m.barbearia_id, m.inicio, m.estado, m.para_nome, c.email, c.nome AS cliente, c.telemovel,
                s.nome AS servico, u.nome AS barbeiro, u.email AS barbeiro_email, b.nome AS barbearia, b.slug, b.morada
         FROM marcacoes m
         JOIN clientes c     ON c.id = m.cliente_id  AND c.barbearia_id = m.barbearia_id
         JOIN servicos s     ON s.id = m.servico_id  AND s.barbearia_id = m.barbearia_id
         JOIN utilizadores u ON u.id = m.barbeiro_id AND u.barbearia_id = m.barbearia_id
         JOIN barbearias b   ON b.id = m.barbearia_id
         WHERE m.id = ?"
    );
    $st->execute([$id]);
    $d = $st->fetch(PDO::FETCH_ASSOC);
    if (!$d) return null;
    $cfg = configBarbearia($pdo, (int)$d['barbearia_id']);
    $d['telefone']      = (string)($cfg['telemovel_contacto'] ?? '');
    $d['email_contacto'] = (string)($cfg['email_contacto'] ?? '');
    return $d;
}

/** HTML do email (tudo escapado). Sem link, não aparece o botão de cancelar. */
function htmlEmailMarcacao(array $d, string $titulo, string $intro, string $link): string {
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $inicio = new DateTime((string)$d['inicio']);
    $linhas = [
        'Serviço'      => $d['servico'],
        'Profissional' => $d['barbeiro'],
        'Quando'       => $inicio->format('d/m/Y') . ' às ' . $inicio->format('H:i'),
    ];
    if (trim((string)($d['morada'] ?? '')) !== '') $linhas['Onde'] = $d['morada'];
    $tabela = '';
    foreach ($linhas as $k => $v) {
        $tabela .= "<tr><td style='color:#888;padding:4px 12px 4px 0'>{$h($k)}</td><td style='padding:4px 0'><strong>{$h($v)}</strong></td></tr>";
    }
    $botao = $link === '' ? '' :
        "<p style='margin:24px 0 8px'><a href='{$h($link)}' style='color:#cda47c'>Cancelar a marcação</a></p>
         <p style='color:#999;font-size:12px'>Só é possível cancelar online até ao prazo definido pela barbearia.</p>";
    $tel = trim((string)($d['telefone'] ?? '')) !== '' ? "<p style='color:#555'>Contacto: {$h($d['telefone'])}</p>" : '';
    return "<div style='font-family:Arial,sans-serif;max-width:500px;margin:0 auto;padding:20px;border:1px solid #eee;border-radius:10px'>
        <h2 style='color:#cda47c;margin:0 0 4px'>{$h($d['barbearia'])}</h2>
        <h3 style='margin:0 0 12px;color:#222'>{$h($titulo)}</h3>
        <p style='color:#333'>{$h($intro)}</p>
        <table style='margin:12px 0'>$tabela</table>
        $tel
        $botao
    </div>";
}

function enviarEmailMarcacao(array $d, string $assunto, string $titulo, string $intro): bool {
    $link = linkCancelar((string)$d['slug'], (int)$d['id'], (int)$d['cliente_id']);
    $html = htmlEmailMarcacao($d, $titulo, $intro, $link);
    return enviarEmailBrevo((string)$d['email'], $assunto, $html, $d['barbearia'] . ' (BarberFlow)', (string)$d['email_contacto']);
}

/** Email depois de confirmar o código (o resultado não interrompe a confirmação). */
function enviarConfirmacaoMarcacao(PDO $pdo, int $id): bool {
    try {
        $d = dadosEmailMarcacao($pdo, $id);
        if (!$d || $d['estado'] !== 'confirmada') return false;
        return enviarEmailMarcacao($d, "Marcação confirmada — {$d['barbearia']}", 'Marcação confirmada', 'Esperamos por ti. Aqui tens os dados da marcação.');
    } catch (Throwable $e) {
        error_log('[BarberFlow] email de confirmação: ' . $e->getMessage());
        return false;
    }
}

/** Email para o barbeiro quando o cliente cancela: para, assunto e html (tudo escapado). */
function emailAvisoCancelamento(array $d): array {
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $inicio = new DateTime((string)$d['inicio']);
    $quando = $inicio->format('d/m') . ' às ' . $inicio->format('H:i');
    $linhas = ['Cliente' => $d['cliente'], 'Serviço' => $d['servico'], 'Quando' => $inicio->format('d/m/Y') . ' às ' . $inicio->format('H:i')];
    if (trim((string)($d['para_nome'] ?? '')) !== '') $linhas = ['Para' => $d['para_nome']] + $linhas;
    if (trim((string)($d['telemovel'] ?? '')) !== '') $linhas['Telemóvel'] = $d['telemovel'];
    $tabela = '';
    foreach ($linhas as $k => $v) {
        $tabela .= "<tr><td style='color:#888;padding:4px 12px 4px 0'>{$h($k)}:</td><td style='padding:4px 0'><strong>{$h($v)}</strong></td></tr>";
    }
    $html = "<div style='font-family:Arial,sans-serif;max-width:500px;margin:0 auto;padding:20px;border:1px solid #eee;border-radius:10px'>
        <h2 style='color:#cda47c;margin:0 0 4px'>{$h($d['barbearia'])}</h2>
        <h3 style='margin:0 0 12px;color:#222'>Marcação cancelada pelo cliente</h3>
        <p style='color:#333'>Olá {$h($d['barbeiro'])}, esta marcação foi cancelada e o horário ficou livre.</p>
        <table style='margin:12px 0'>$tabela</table>
    </div>";
    return ['para' => (string)($d['barbeiro_email'] ?? ''), 'assunto' => "Marcação cancelada: $quando — {$d['cliente']}", 'html' => $html];
}

/** Avisa o barbeiro por email que o cliente cancelou (o resultado não interrompe o cancelamento). */
function avisarBarbeiroCancelamento(PDO $pdo, int $id): bool {
    try {
        $d = dadosEmailMarcacao($pdo, $id);
        if (!$d) return false;
        $e = emailAvisoCancelamento($d);
        return enviarEmailBrevo($e['para'], $e['assunto'], $e['html'], $d['barbearia'] . ' (BarberFlow)');
    } catch (Throwable $ex) {
        error_log('[BarberFlow] aviso de cancelamento: ' . $ex->getMessage());
        return false;
    }
}

function enviarLembreteMarcacao(PDO $pdo, int $id): bool {
    $d = dadosEmailMarcacao($pdo, $id);
    if (!$d || $d['estado'] !== 'confirmada') return false;
    $hora = (new DateTime((string)$d['inicio']))->format('H:i');
    return enviarEmailMarcacao($d, "Lembrete: a tua marcação às {$hora} — {$d['barbearia']}", 'Lembrete da tua marcação', 'Até breve! Lembramos-te da tua marcação.');
}

/**
 * Marcações que precisam de lembrete: confirmadas, nas próximas 24 h (e daqui a mais de 1 h),
 * confirmadas há mais de 1 h e ainda sem lembrete.
 */
function lembretesPorEnviar(PDO $pdo, int $bid, string $agora): array {
    $t = strtotime($agora);
    $st = $pdo->prepare(
        "SELECT id FROM marcacoes
         WHERE barbearia_id = ? AND estado = 'confirmada' AND lembrete_email_em IS NULL
           AND inicio > ? AND inicio <= ? AND (verificado_em IS NULL OR verificado_em <= ?)
         ORDER BY inicio LIMIT " . LEMBRETE_MAX_POR_VEZ
    );
    $st->execute([$bid, date('Y-m-d H:i:s', $t + 3600), date('Y-m-d H:i:s', $t + 86400), date('Y-m-d H:i:s', $t - 3600)]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Envia os lembretes em falta (no máximo de 10 em 10 min). Devolve quantos saíram. [$enviar] só nos testes. */
function enviarLembretes(PDO $pdo, int $bid, ?string $agora = null, ?callable $enviar = null): int {
    try {
        $agora ??= date('Y-m-d H:i:s');
        $cfg = new Configuracao($pdo, $bid);
        $ultima = (string)($cfg->read()['lembretes_verificados_em'] ?? '');
        if ($ultima !== '' && strtotime($agora) - strtotime($ultima) < LEMBRETE_INTERVALO_S) return 0;
        $cfg->save(['lembretes_verificados_em' => $agora]);

        $enviar ??= fn(int $id): bool => enviarLembreteMarcacao($pdo, $id);
        $marcar  = $pdo->prepare("UPDATE marcacoes SET lembrete_email_em = ? WHERE id = ? AND barbearia_id = ? AND lembrete_email_em IS NULL");
        $desfaz  = $pdo->prepare("UPDATE marcacoes SET lembrete_email_em = NULL WHERE id = ? AND barbearia_id = ?");
        $n = 0;
        foreach (lembretesPorEnviar($pdo, $bid, $agora) as $id) {
            // Marca primeiro: dois pedidos ao mesmo tempo não enviam o mesmo lembrete
            $marcar->execute([$agora, $id, $bid]);
            if ($marcar->rowCount() !== 1) continue;
            if ($enviar($id)) { $n++; } else { $desfaz->execute([$id, $bid]); }
        }
        return $n;
    } catch (Throwable $e) {
        error_log('[BarberFlow] lembretes: ' . $e->getMessage());
        return 0;
    }
}
