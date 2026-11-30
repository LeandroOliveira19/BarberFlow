<?php
declare(strict_types=1);

// Regista cada movimento de stock: entrada, transferência, consumo, perda ou ajuste.

function registarMovimento(
    PDO $pdo,
    int $barbeariaId,
    int $materialId,
    ?int $bancadaId,
    int $utilizadorId,
    string $tipo,
    float $quantidade,
    ?string $motivo = null
): void {
    $stmt = $pdo->prepare(
        "INSERT INTO movimentos_stock (barbearia_id, material_id, bancada_id, utilizador_id, tipo, quantidade, motivo)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([$barbeariaId, $materialId, $bancadaId, $utilizadorId, $tipo, $quantidade, $motivo]);
}
