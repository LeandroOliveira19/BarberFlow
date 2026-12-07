<?php
declare(strict_types=1);

// #LOGIN #SESSAO #CONVITE: contas da gestão (tentativas de login, sessão, códigos de segurança e convites).

const LOGIN_MAX_POR_EMAIL = 5;    // falhas por email em LOGIN_JANELA_MIN minutos
const LOGIN_MAX_POR_IP    = 20;   // falhas por IP na mesma janela
const LOGIN_JANELA_MIN    = 15;
/** Hash bcrypt de um texto aleatório: usado quando o email não existe, para o login demorar o mesmo. */
const LOGIN_HASH_FICTICIO = '$2y$10$iLJ/ahhix4QOBuGsF5ttCOp6t3Q210tocPb2Y3RJvzagk79EKIZbu';   // de 32 hex aleatórios, descartados

/** Minutos que faltam se o email ou o IP excederam o limite de falhas; null se pode tentar. */
function tentativasExcedidas(PDO $pdo, string $email, string $ip): ?int {
    $janela = "criado_em > (NOW() - INTERVAL " . LOGIN_JANELA_MIN . " MINUTE)";
    foreach ([['email', $email, LOGIN_MAX_POR_EMAIL], ['ip', $ip, LOGIN_MAX_POR_IP]] as [$campo, $valor, $max]) {
        $st = $pdo->prepare("SELECT COUNT(*), MIN(criado_em) FROM tentativas_login WHERE $campo = ? AND $janela");
        $st->execute([$valor]);
        [$n, $primeira] = $st->fetch(PDO::FETCH_NUM);
        if ((int)$n >= $max) {
            $st = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, NOW(), ? + INTERVAL " . LOGIN_JANELA_MIN . " MINUTE)");
            $st->execute([$primeira]);
            return max(1, (int)ceil(((int)$st->fetchColumn()) / 60));
        }
    }
    return null;
}

function registarTentativaFalhada(PDO $pdo, string $email, string $ip): void {
    $pdo->prepare("INSERT INTO tentativas_login (email, ip) VALUES (?, ?)")->execute([mb_substr($email, 0, 150), mb_substr($ip, 0, 45)]);
    $pdo->exec("DELETE FROM tentativas_login WHERE criado_em < (NOW() - INTERVAL 1 DAY)");
}

function limparTentativas(PDO $pdo, string $email): void {
    $pdo->prepare("DELETE FROM tentativas_login WHERE email = ?")->execute([$email]);
}

/** Conta criada por convite e ainda não ativada (o barbeiro ainda não escolheu a senha). */
function contaPorAtivar(array $u): bool {
    return !empty($u['convite_token_hash']);
}

/** Login concluído: novo id de sessão (contra fixação de sessão) e os dados que a gestão usa. */
function iniciarSessaoUtilizador(array $u): void {
    session_regenerate_id(true);
    unset($_SESSION['login_2fa']);
    $_SESSION['utilizador_id']   = (int)$u['id'];
    $_SESSION['utilizador_nome'] = $u['nome'];
    $_SESSION['barbearia_id']    = (int)$u['barbearia_id'];
    $_SESSION['tipo']            = $u['tipo'];
    $_SESSION['precisa_alterar_password'] = (int)($u['precisa_alterar_password'] ?? 0);
    $_SESSION['sessao_versao']   = (int)($u['sessao_versao'] ?? 0);
}

/** A sessão continua válida se a conta estiver ativa e a senha não tiver mudado desde o login. */
function sessaoAindaValida(PDO $pdo, int $uid, int $versao): bool {
    $st = $pdo->prepare("SELECT sessao_versao FROM utilizadores WHERE id = ? AND ativo = 1");
    $st->execute([$uid]);
    $atual = $st->fetchColumn();
    return $atual !== false && (int)$atual === $versao;
}

/** Código 2FA certo e ainda não usado (cada código só serve uma vez). */
function totpAceitar(PDO $pdo, int $uid, string $segredo, string $codigo): bool {
    require_once __DIR__ . '/totp.php';
    $passo = totpPasso($segredo, $codigo, time());
    if ($passo === null) return false;
    // Só um pedido consegue gravar este passo: o mesmo código usado duas vezes falha na segunda
    $up = $pdo->prepare("UPDATE utilizadores SET totp_ultimo_passo = ? WHERE id = ? AND (totp_ultimo_passo IS NULL OR totp_ultimo_passo < ?)");
    $up->execute([$passo, $uid, $passo]);
    return $up->rowCount() === 1;
}

/* ---------- Senhas e códigos de segurança por email ---------- */

const CODIGO_SEG_VALIDADE_MIN = 15;
const CODIGO_SEG_MAX_TENTATIVAS = 5;

/** Mínimo 8 caracteres, com pelo menos uma letra e um algarismo. */
function senhaValida(string $s): bool {
    return mb_strlen($s) >= 8 && preg_match('/\p{L}/u', $s) && preg_match('/\d/', $s);
}

const SENHA_REGRA = 'A senha tem de ter pelo menos 8 caracteres, com letras e números.';

const CODIGO_SEG_MAX_PEDIDOS = 3;   // por conta e finalidade, em 15 minutos

/** Ainda pode pedir um código novo? (no máximo 3 em 15 minutos) */
function podeCriarCodigo(PDO $pdo, int $uid, string $finalidade): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM codigos_seguranca
                         WHERE utilizador_id = ? AND finalidade = ? AND criado_em > NOW() - INTERVAL 15 MINUTE");
    $st->execute([$uid, $finalidade]);
    return (int)$st->fetchColumn() < CODIGO_SEG_MAX_PEDIDOS;
}

/** Cria um código de 6 dígitos (só o hash fica na BD) e invalida os anteriores da mesma finalidade. */
function criarCodigoSeguranca(PDO $pdo, int $uid, string $finalidade): string {
    $pdo->prepare("UPDATE codigos_seguranca SET usado = 1 WHERE utilizador_id = ? AND finalidade = ? AND usado = 0")
        ->execute([$uid, $finalidade]);
    $codigo = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $pdo->prepare("INSERT INTO codigos_seguranca (utilizador_id, finalidade, codigo_hash, expira_em)
                   VALUES (?, ?, ?, NOW() + INTERVAL " . CODIGO_SEG_VALIDADE_MIN . " MINUTE)")
        ->execute([$uid, $finalidade, password_hash($codigo, PASSWORD_DEFAULT)]);
    return $codigo;
}

/** Valida e gasta o código (uso único). Cada erro conta; ao 5.º erro o código deixa de servir. */
function validarCodigoSeguranca(PDO $pdo, int $uid, string $finalidade, string $codigo): bool {
    $st = $pdo->prepare("SELECT id, codigo_hash, tentativas FROM codigos_seguranca
                         WHERE utilizador_id = ? AND finalidade = ? AND usado = 0 AND expira_em > NOW()
                         ORDER BY id DESC LIMIT 1");
    $st->execute([$uid, $finalidade]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c || (int)$c['tentativas'] >= CODIGO_SEG_MAX_TENTATIVAS) return false;
    if (preg_match('/^\d{6}$/', $codigo) && password_verify($codigo, $c['codigo_hash'])) {
        $pdo->prepare("UPDATE codigos_seguranca SET usado = 1 WHERE id = ?")->execute([(int)$c['id']]);
        return true;
    }
    $pdo->prepare("UPDATE codigos_seguranca SET tentativas = tentativas + 1 WHERE id = ?")->execute([(int)$c['id']]);
    return false;
}

/** Grava a senha nova (hash), tira a obrigação de a mudar e faz cair as outras sessões. */
function definirSenha(PDO $pdo, int $uid, string $senha): void {
    $pdo->prepare("UPDATE utilizadores SET password_hash = ?, precisa_alterar_password = 0, sessao_versao = sessao_versao + 1 WHERE id = ?")
        ->execute([password_hash($senha, PASSWORD_DEFAULT), $uid]);
}

/* ---------- Convites de barbeiros ---------- */

const CONVITE_VALIDADE_HORAS = 48;

/** Novo convite (o anterior deixa de valer). Devolve o token em claro: na BD fica só o sha256. */
function criarConvite(PDO $pdo, int $uid): string {
    $token = bin2hex(random_bytes(32));
    $pdo->prepare("UPDATE utilizadores SET convite_token_hash = ?, convite_expira_em = NOW() + INTERVAL " . CONVITE_VALIDADE_HORAS . " HOUR
                   WHERE id = ?")->execute([hash('sha256', $token), $uid]);
    return $token;
}

/** Utilizador do convite, se o token for válido e não tiver expirado. */
function utilizadorPorConvite(PDO $pdo, string $token): ?array {
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) return null;
    $st = $pdo->prepare("SELECT * FROM utilizadores WHERE convite_token_hash = ? AND convite_expira_em > NOW() AND ativo = 1");
    $st->execute([hash('sha256', $token)]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** O barbeiro escolheu a senha: a conta fica ativa e o link deixa de servir. */
function ativarConta(PDO $pdo, int $uid, string $senha): void {
    $pdo->prepare("UPDATE utilizadores SET password_hash = ?, convite_token_hash = NULL, convite_expira_em = NULL,
                   precisa_alterar_password = 0 WHERE id = ?")->execute([password_hash($senha, PASSWORD_DEFAULT), $uid]);
}

/** URL absoluto de gestao/ativar.php (a partir do pedido atual, que corre dentro de gestao/). */
function linkAtivacao(string $token): string {
    $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    $host  = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $dir   = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/gestao/index.php'))), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir . '/ativar.php?t=' . $token;
}

/** Fecha a sessão aberta neste browser (para não se entrar na conta de outra pessoa). */
function terminarSessaoAtual(): void {
    $_SESSION = [];
    session_regenerate_id(true);
}

/** Cookie "Lembrar o meu email": só o email, nunca a senha. */
function guardarCookieEmail(?string $email): void {
    $opcoes = ['path' => '/', 'httponly' => true, 'samesite' => 'Lax',
               'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')];
    if ($email === null) {
        if (isset($_COOKIE['bf_email'])) setcookie('bf_email', '', ['expires' => time() - 3600] + $opcoes);
        return;
    }
    setcookie('bf_email', $email, ['expires' => time() + 30 * 86400] + $opcoes);
}
