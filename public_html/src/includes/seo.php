<?php
// src/includes/seo.php
// Metadados de SEO e de compartilhamento (Google, WhatsApp, Facebook, LinkedIn...)
// num só lugar. Cada página pública chama seoHead() dentro do <head>, no lugar
// da tag <title>:
//
//   require_once __DIR__ . '/includes/seo.php';
//   seoHead([
//       'title'       => 'Sobre Nós - Encontre o Campo',
//       'description' => 'Texto de até ~160 caracteres.',
//       'path'        => '/sobre',              // URL canônica: sem /src e sem .php
//   ]);

const SEO_SITE_URL         = 'https://encontreocampo.com.br';
const SEO_SITE_NAME        = 'Encontre o Campo';
const SEO_DEFAULT_IMAGE    = '/img/logo-nova.png';
const SEO_DEFAULT_DESCRIPTION = 'Marketplace agrícola que conecta produtores rurais, compradores e transportadores. Negocie frutas e produtos do campo direto com quem produz, em todo o Brasil.';

/** URL absoluta a partir de um caminho que começa na raiz do site ("/faq"). */
function seoUrl($path) {
    return SEO_SITE_URL . '/' . ltrim($path, '/');
}

/**
 * Resolve um caminho relativo salvo no banco (ex.: "../uploads/produtos/x.jpg")
 * contra a pasta onde ele faz sentido (ex.: "/src/vendedor/") e devolve a URL
 * absoluta. Caminhos que já são URLs completas voltam como estão.
 */
function seoUrlDeCaminho($caminho, $pastaBase) {
    $caminho = trim((string)$caminho);
    if ($caminho === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $caminho)) {
        return $caminho;
    }
    if ($caminho[0] === '/') {
        return seoUrl($caminho);
    }

    $partes = array_values(array_filter(explode('/', trim($pastaBase, '/')), 'strlen'));
    foreach (explode('/', $caminho) as $parte) {
        if ($parte === '' || $parte === '.') {
            continue;
        }
        if ($parte === '..') {
            array_pop($partes);
        } else {
            $partes[] = $parte;
        }
    }
    return seoUrl(implode('/', array_map('rawurlencode', $partes)));
}

/** Texto curto e limpo para meta description (sem HTML, espaços extras ou corte no meio da palavra). */
function seoResumo($texto, $max = 160) {
    $texto = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$texto)));
    if (mb_strlen($texto, 'UTF-8') <= $max) {
        return $texto;
    }
    $corte = mb_substr($texto, 0, $max - 1, 'UTF-8');
    $ultimoEspaco = mb_strrpos($corte, ' ', 0, 'UTF-8');
    if ($ultimoEspaco !== false && $ultimoEspaco > $max * 0.6) {
        $corte = mb_substr($corte, 0, $ultimoEspaco, 'UTF-8');
    }
    return rtrim($corte, " ,.;:-") . '…';
}

/**
 * Imprime <title>, description, canonical, Open Graph, Twitter Card e,
 * opcionalmente, dados estruturados JSON-LD.
 *
 * Opções:
 *   title       (obrigatório) título completo da página
 *   description texto da meta description (padrão: descrição do site)
 *   path        caminho canônico a partir da raiz, com query string se precisar
 *   image       URL absoluta da imagem de compartilhamento (padrão: logo)
 *   type        og:type — website (padrão), product, profile, article
 *   noindex     true para páginas que não devem aparecer no Google (ex.: login)
 *   jsonld      array (um objeto schema.org) ou lista de arrays
 */
function seoHead(array $o) {
    $e = function ($v) {
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    };

    $title       = $o['title'] ?? SEO_SITE_NAME;
    $description = seoResumo($o['description'] ?? SEO_DEFAULT_DESCRIPTION);
    $url         = isset($o['path']) ? seoUrl($o['path']) : null;
    $image       = $o['image'] ?? seoUrl(SEO_DEFAULT_IMAGE);
    $type        = $o['type'] ?? 'website';

    echo '<title>' . $e($title) . "</title>\n";
    echo '    <meta name="description" content="' . $e($description) . "\">\n";
    if (!empty($o['noindex'])) {
        echo "    <meta name=\"robots\" content=\"noindex, follow\">\n";
    }
    if ($url) {
        echo '    <link rel="canonical" href="' . $e($url) . "\">\n";
    }

    // Open Graph: é o que WhatsApp, Facebook e LinkedIn usam na prévia do link.
    echo '    <meta property="og:site_name" content="' . $e(SEO_SITE_NAME) . "\">\n";
    echo "    <meta property=\"og:locale\" content=\"pt_BR\">\n";
    echo '    <meta property="og:type" content="' . $e($type) . "\">\n";
    echo '    <meta property="og:title" content="' . $e($title) . "\">\n";
    echo '    <meta property="og:description" content="' . $e($description) . "\">\n";
    if ($url) {
        echo '    <meta property="og:url" content="' . $e($url) . "\">\n";
    }
    echo '    <meta property="og:image" content="' . $e($image) . "\">\n";
    echo '    <meta property="og:image:alt" content="' . $e($title) . "\">\n";
    echo "    <meta name=\"twitter:card\" content=\"summary_large_image\">\n";

    if (!empty($o['jsonld'])) {
        $blocos = isset($o['jsonld']['@type']) ? [$o['jsonld']] : $o['jsonld'];
        foreach ($blocos as $bloco) {
            $bloco = ['@context' => 'https://schema.org'] + $bloco;
            // JSON_HEX_TAG impede que um "</script>" vindo de texto do usuário
            // (nome ou descrição do anúncio) feche a tag antes da hora.
            $json = json_encode(
                $bloco,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
            );
            if ($json !== false) {
                echo "    <script type=\"application/ld+json\">" . $json . "</script>\n";
            }
        }
    }
}
