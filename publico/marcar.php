<?php
// #ANTIGO: página antiga; agora é o módulo "marcar" do index.php público.
require __DIR__ . '/../config/redirecionar_antigo.php';
redirecionarParaModulo('../index.php', 'marcar', 'formulario');
