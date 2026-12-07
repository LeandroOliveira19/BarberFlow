<?php
// #ANTIGO: página antiga; agora é o módulo "verificar" do index.php público.
require __DIR__ . '/../config/redirecionar_antigo.php';
redirecionarParaModulo('../index.php', 'verificar', 'formulario');
