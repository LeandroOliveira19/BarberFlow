<?php
declare(strict_types=1);
// #BANCADAS: reativa a bancada (POST).
if (count(get_included_files()) === 1) { header('Location: ../../index.php'); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirecionar(urlModulo('bancadas', 'listar'));

(new Bancada($pdo, $bid))->setAtiva((int)($_POST['id'] ?? 0), true);   // objects/Bancada.php

flash('sucesso', 'Bancada reativada.');
redirecionar(urlModulo('bancadas', 'listar'));
