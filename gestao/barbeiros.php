<?php
// #ANTIGO: página antiga; agora é o módulo "barbeiros" do gestao/index.php.
require __DIR__ . '/../config/redirecionar_antigo.php';
redirecionarParaModulo('index.php', 'barbeiros', 'listar');
