<?php
// Página antiga: agora é o módulo "servicos" do gestao/index.php.
require __DIR__ . '/../config/redirecionar_antigo.php';
redirecionarParaModulo('index.php', 'servicos', 'listar');
