<?php
declare(strict_types=1);

// #SITE #SERVICOS: ícone de cada serviço no site, pelo nome (as mesmas regras da app).

/** 'corte', 'barba', 'corte_barba', 'tratamento' ou 'outro'. */
function tipoServico(string $nome): string {
    $n = mb_strtolower($nome, 'UTF-8');
    $n = strtr($n, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c']);
    $tem = fn(array $palavras): bool => array_filter($palavras, fn($p) => str_contains($n, $p)) !== [];
    $corte = $tem(['corte', 'cabelo', 'degrade', 'fade']);
    $barba = $tem(['barba', 'barbo']);
    if ($corte && $barba) return 'corte_barba';
    if ($barba) return 'barba';
    if ($corte) return 'corte';
    if ($tem(['alisamento', 'tratamento', 'coloracao', 'pintura', 'hidrata', 'madeixa', 'pigment'])) return 'tratamento';
    return 'outro';
}

/** SVG do ícone (24×24, na cor do texto). */
function iconeServico(string $tipo): string {
    $tesoura = 'M9.64,7.64c0.23,-0.5 0.36,-1.05 0.36,-1.64 0,-2.21 -1.79,-4 -4,-4S2,3.79 2,6s1.79,4 4,4c0.59,0 1.14,-0.13 1.64,-0.36L10,12l-2.36,2.36C7.14,14.13 6.59,14 6,14c-2.21,0 -4,1.79 -4,4s1.79,4 4,4 4,-1.79 4,-4c0,-0.59 -0.13,-1.14 -0.36,-1.64L12,14l7,7h3v-1L9.64,7.64zM6,8c-1.1,0 -2,-0.89 -2,-2s0.9,-2 2,-2 2,0.89 2,2 -0.9,2 -2,2zM6,20c-1.1,0 -2,-0.89 -2,-2s0.9,-2 2,-2 2,0.89 2,2 -0.9,2 -2,2zM12,12.5c-0.28,0 -0.5,-0.22 -0.5,-0.5s0.22,-0.5 0.5,-0.5 0.5,0.22 0.5,0.5 -0.22,0.5 -0.5,0.5zM19,3l-6,6 2,2 7,-7L22,3z';
    $navalha = ['M3,13.2L13.6,2.6c1.1,-1.1 2.9,-1.1 4,0l0.8,0.8c0.4,0.4 0.4,1 0,1.4L7.2,16z', 'M8.4,16.6l1.6,-1.6 10.6,4.3c0.8,0.3 1,1.2 0.5,1.8l-0.2,0.2c-0.4,0.4 -1,0.5 -1.5,0.2z'];
    $caminhos = match ($tipo) {
        'barba'       => [...$navalha, 'M7.6,14.8m-1.5,0a1.5,1.5 0,1 1,3 0a1.5,1.5 0,1 1,-3 0'],
        'corte_barba' => [str_replace('M12,12.5c-0.28,0 -0.5,-0.22 -0.5,-0.5s0.22,-0.5 0.5,-0.5 0.5,0.22 0.5,0.5 -0.22,0.5 -0.5,0.5z', '', $tesoura), ...$navalha],
        'tratamento'  => ['M17.66,8L12,2.35 6.34,8C4.78,9.56 4,11.64 4,13.64s0.78,4.11 2.34,5.67 3.61,2.35 5.66,2.35 4.1,-0.79 5.66,-2.35S20,15.64 20,13.64 19.22,9.56 17.66,8zM6,14c0.01,-2 0.62,-3.27 1.76,-4.4L12,5.27l4.24,4.38C17.38,10.77 17.99,12 18,14H6z'],
        default       => [$tesoura],
    };
    $paths = implode('', array_map(fn($d) => '<path d="' . $d . '"/>', $caminhos));
    return '<svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor" aria-hidden="true">' . $paths . '</svg>';
}
