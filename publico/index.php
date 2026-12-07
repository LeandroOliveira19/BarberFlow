<?php
// #ANTIGO: página antiga; agora é o módulo "site" do index.php público.
require __DIR__ . '/../config/redirecionar_antigo.php';
redirecionarParaModulo('../index.php', 'site', 'ver');
