<?php
declare(strict_types=1);

// #LIMITE #CODIGO: limite de pedidos de código de marcação, por email e por IP (site e API).
// Cada pedido manda um email: sem limite, dava para encher a caixa de correio de alguém e ocupar a agenda.

const PEDIDOS_JANELA_MIN    = 60;
const PEDIDOS_MAX_POR_EMAIL = 8;    // marcar e reenviar contam os dois
const PEDIDOS_MAX_POR_IP    = 30;   // folgado: várias pessoas podem partilhar o IP (Wi-Fi da barbearia, dados móveis)

/** Identifica o IP no limite. Em IPv6 conta a rede /64, porque cada cliente tem muitos endereços. */
function chaveIpPedidos(string $ip): string {
    $bin = (string)@inet_pton($ip);
    if (strlen($bin) === 16) {
        $mapeado = str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff");   // IPv4 escrito como IPv6
        $bin = $mapeado ? substr($bin, 12) : substr($bin, 0, 8);
    }
    return 'm:' . substr(hash('sha256', $bin), 0, 40);
}

/**
 * Conta um pedido de código. Devolve null se pode seguir, ou os minutos que faltam se passou o limite.
 * Usa a tabela tentativas_login com chaves próprias, para não gastar as tentativas de login do mesmo IP.
 */
function limitePedidosCodigo(PDO $pdo, string $email, ?string $ip = null): ?int {
    $chaveEmail = 'marcar:' . hash('sha256', mb_strtolower(trim($email)));
    $chaveIp    = chaveIpPedidos($ip ?? (string)($_SERVER['REMOTE_ADDR'] ?? ''));

    // Regista primeiro e conta depois: dois pedidos ao mesmo tempo não passam os dois no último lugar
    $pdo->prepare("INSERT INTO tentativas_login (email, ip) VALUES (?, ?)")->execute([$chaveEmail, $chaveIp]);
    $id = (int)$pdo->lastInsertId();

    $limites = [['ip', $chaveIp, PEDIDOS_MAX_POR_IP]];
    if ($email !== '') $limites[] = ['email', $chaveEmail, PEDIDOS_MAX_POR_EMAIL];
    foreach ($limites as [$campo, $valor, $max]) {
        $st = $pdo->prepare(
            "SELECT COUNT(*), TIMESTAMPDIFF(SECOND, NOW(), MIN(criado_em) + INTERVAL " . PEDIDOS_JANELA_MIN . " MINUTE)
             FROM tentativas_login WHERE $campo = ? AND criado_em > (NOW() - INTERVAL " . PEDIDOS_JANELA_MIN . " MINUTE)"
        );
        $st->execute([$valor]);
        [$n, $segundos] = $st->fetch(PDO::FETCH_NUM);
        if ((int)$n > $max) {
            // Um pedido recusado não conta: quem insiste não fica bloqueado para sempre
            $pdo->prepare("DELETE FROM tentativas_login WHERE id = ?")->execute([$id]);
            return max(1, (int)ceil((int)$segundos / 60));
        }
    }
    $pdo->exec("DELETE FROM tentativas_login WHERE criado_em < (NOW() - INTERVAL 1 DAY)");
    return null;
}

function mensagemLimitePedidos(int $minutos): string {
    return "Demasiados pedidos. Tenta daqui a {$minutos} minuto" . ($minutos > 1 ? 's' : '') . ' ou contacta a barbearia.';
}
