<?php
declare(strict_types=1);

// #SENHA #CONVITE #BARBEIROS: tudo o que trata a palavra-passe das contas da gestão.
// As páginas com formulário (ativar.php, recuperar.php, perfil e barbeiros/criar) só chamam estas funções.

const SENHA_REGRA = 'A senha tem de ter pelo menos 8 caracteres, com letras e números.';

/** Mínimo 8 caracteres, com pelo menos uma letra e um algarismo. */
function senhaValida(string $s): bool {
    return mb_strlen($s) >= 8 && preg_match('/\p{L}/u', $s) && preg_match('/\d/', $s);
}

/** Valida a senha nova e a confirmação do formulário: devolve a mensagem de erro ou null se estiver tudo certo. */
function erroNovaSenha(string $nova, string $confirmar): ?string {
    if (!senhaValida($nova)) return SENHA_REGRA;
    if ($nova !== $confirmar) return 'As duas senhas não coincidem.';
    return null;
}

/** Senha gerada ao convidar um barbeiro: aleatória e nunca mostrada, por isso ninguém a conhece.
 *  Só o link do convite permite ao barbeiro escolher a verdadeira. Devolve já o hash. */
function hashSenhaGerada(): string {
    return password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
}

/** Grava a senha nova (hash), tira a obrigação de a mudar e faz cair as outras sessões. */
function definirSenha(PDO $pdo, int $uid, string $senha): void {
    $pdo->prepare("UPDATE utilizadores SET password_hash = ?, precisa_alterar_password = 0, sessao_versao = sessao_versao + 1 WHERE id = ?")
        ->execute([password_hash($senha, PASSWORD_DEFAULT), $uid]);
}

/** O barbeiro escolheu a senha no link do convite: a conta fica ativa e o link deixa de servir. */
function ativarConta(PDO $pdo, int $uid, string $senha): void {
    $pdo->prepare("UPDATE utilizadores SET password_hash = ?, convite_token_hash = NULL, convite_expira_em = NULL,
                   precisa_alterar_password = 0 WHERE id = ?")->execute([password_hash($senha, PASSWORD_DEFAULT), $uid]);
}
