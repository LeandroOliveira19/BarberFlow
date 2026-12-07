<?php
// #ANTIGO: página antiga; agora é o módulo "fornecedores" do gestao/index.php.
require __DIR__ . '/../config/redirecionar_antigo.php';
redirecionarParaModulo('index.php', 'fornecedores', 'listar');
