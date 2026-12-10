<?php
// src/functions/imagem_functions.php
// Guarda as imagens enviadas já reduzidas, para o disco do servidor não encher:
// foto de celular (3–5 MB) vira 150–400 KB sem diferença visível na tela.
//   - lado maior de no máximo IMAGEM_LADO_MAXIMO px (proporção mantida)
//   - gira conforme a orientação gravada pela câmera (EXIF), senão fica deitada
//   - tira os metadados (GPS, modelo do celular...) — ninguém vê de onde a foto saiu
//   - WebP por padrão; JPEG quando a imagem pode ser compartilhada em redes
//     sociais (foto de anúncio vira a prévia do link no WhatsApp/Facebook)
// Sem a extensão GD no servidor (ou com imagem que o GD não abre), guarda o
// arquivo original como chegou: o upload nunca falha por causa da redução.
//
// Miniaturas: as fotos de anúncio (formato 'jpg') ganham também uma cópia pequena
// em <pasta>/mini/<nome>.webp (lado maior IMAGEM_MINI_LADO px), usada nos cartões
// das listagens via urlMiniatura(). Sem a miniatura, o cartão usa a foto normal.

const IMAGEM_LADO_MAXIMO = 1600;
const IMAGEM_QUALIDADE = 80;
const IMAGEM_MINI_LADO = 480;
const IMAGEM_MINI_QUALIDADE = 72;

/**
 * Salva a imagem enviada ($tmp, de $_FILES) em $destinoSemExtensao + extensão final.
 * $formato: 'webp' ou 'jpg'. Retorna o caminho completo salvo, ou null se falhou.
 * A validação do tipo do arquivo continua sendo de quem chama (antes desta função).
 */
function salvarImagemOtimizada(string $tmp, string $destinoSemExtensao, string $formato = 'webp'): ?string
{
    $info = @getimagesize($tmp);
    // GIF fica de fora: o GD perderia a animação (é guardado como veio)
    $tipos = [IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng',
              IMAGETYPE_WEBP => 'imagecreatefromwebp'];
    $abrir = $info ? ($tipos[$info[2]] ?? null) : null;
    $fotoDeAnuncio = $formato === 'jpg';
    if ($formato === 'webp' && !function_exists('imagewebp')) {
        $formato = 'jpg';
    }

    $imagem = ($abrir && function_exists($abrir) && function_exists('imagecreatetruecolor')) ? @$abrir($tmp) : false;
    if (!$imagem) {
        // Sem GD (ou formato que ele não abre): guarda como veio, com a extensão original
        $extensao = $info ? (image_type_to_extension($info[2], false) ?: 'jpg') : 'jpg';
        $destino = $destinoSemExtensao . '.' . ($extensao === 'jpeg' ? 'jpg' : $extensao);
        return (is_uploaded_file($tmp) ? move_uploaded_file($tmp, $destino) : rename($tmp, $destino)) ? $destino : null;
    }

    // Orientação da câmera (só JPEG tem EXIF)
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($tmp);
        $graus = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
        if ($graus) {
            $girada = imagerotate($imagem, $graus, 0);
            if ($girada) {
                unset($imagem);
                $imagem = $girada;
            }
        }
    }

    $largura = imagesx($imagem);
    $altura = imagesy($imagem);
    $escala = min(1, IMAGEM_LADO_MAXIMO / max($largura, $altura));
    $novaLargura = max(1, (int) round($largura * $escala));
    $novaAltura = max(1, (int) round($altura * $escala));

    $nova = imagecreatetruecolor($novaLargura, $novaAltura);
    if ($formato === 'webp') {
        // mantém a transparência de PNG/GIF
        imagealphablending($nova, false);
        imagesavealpha($nova, true);
        imagefill($nova, 0, 0, imagecolorallocatealpha($nova, 0, 0, 0, 127));
    } else {
        // JPEG não tem transparência: fundo branco
        imagefill($nova, 0, 0, imagecolorallocate($nova, 255, 255, 255));
    }
    imagecopyresampled($nova, $imagem, 0, 0, 0, 0, $novaLargura, $novaAltura, $largura, $altura);
    unset($imagem);

    $destino = $destinoSemExtensao . '.' . $formato;
    $ok = $formato === 'webp' ? imagewebp($nova, $destino, IMAGEM_QUALIDADE) : imagejpeg($nova, $destino, IMAGEM_QUALIDADE + 5);
    unset($nova);
    if (!$ok) {
        @unlink($destino);
        return null;
    }
    @unlink($tmp);
    if ($fotoDeAnuncio) {
        criarMiniatura($destino); // se falhar, o cartão usa a foto normal
    }
    return $destino;
}

/** Onde fica a miniatura de uma imagem: produtos/abc.jpg -> produtos/mini/abc.webp */
function caminhoMiniatura(string $arquivo): string
{
    $arquivo = str_replace('\\', '/', $arquivo);
    $pasta = dirname($arquivo);
    $nome = pathinfo($arquivo, PATHINFO_FILENAME);
    return ($pasta === '.' ? '' : $pasta . '/') . 'mini/' . $nome . (function_exists('imagewebp') ? '.webp' : '.jpg');
}

/** Gera a miniatura da imagem já salva. Retorna o caminho dela, ou null (sem GD, formato estranho...). */
function criarMiniatura(string $arquivo): ?string
{
    $info = @getimagesize($arquivo);
    $tipos = [IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_WEBP => 'imagecreatefromwebp'];
    $abrir = $info ? ($tipos[$info[2]] ?? null) : null;
    if (!$abrir || !function_exists($abrir) || !function_exists('imagecreatetruecolor')) {
        return null;
    }
    $imagem = @$abrir($arquivo);
    if (!$imagem) {
        return null;
    }
    $largura = imagesx($imagem);
    $altura = imagesy($imagem);
    $escala = min(1, IMAGEM_MINI_LADO / max($largura, $altura));
    $novaLargura = max(1, (int) round($largura * $escala));
    $novaAltura = max(1, (int) round($altura * $escala));
    $nova = imagecreatetruecolor($novaLargura, $novaAltura);
    imagefill($nova, 0, 0, imagecolorallocate($nova, 255, 255, 255));
    imagecopyresampled($nova, $imagem, 0, 0, 0, 0, $novaLargura, $novaAltura, $largura, $altura);
    unset($imagem);

    $destino = caminhoMiniatura($arquivo);
    if (!is_dir(dirname($destino)) && !@mkdir(dirname($destino), 0755, true)) {
        return null;
    }
    $ok = function_exists('imagewebp') ? imagewebp($nova, $destino, IMAGEM_MINI_QUALIDADE) : imagejpeg($nova, $destino, IMAGEM_MINI_QUALIDADE + 5);
    unset($nova);
    if (!$ok) {
        @unlink($destino);
        return null;
    }
    return $destino;
}

/**
 * Endereço para o cartão de listagem: a miniatura, se ela existir, senão a própria imagem.
 * $url é o endereço usado na página (ex.: "uploads/produtos/abc.jpg") e $pastaDaPagina
 * a pasta de onde ele é relativo (normalmente __DIR__ da página).
 */
function urlMiniatura(string $url, string $pastaDaPagina): string
{
    if ($url === '' || preg_match('#^(https?:)?//#i', $url)) {
        return $url;
    }
    $mini = caminhoMiniatura($url);
    return is_file(rtrim($pastaDaPagina, '/\\') . '/' . $mini) ? $mini : $url;
}

/** Apaga a miniatura junto com a imagem (quem apaga a foto do anúncio chama isto também). */
function apagarMiniatura(string $arquivo): void
{
    foreach (['.webp', '.jpg'] as $extensao) {
        $mini = dirname(str_replace('\\', '/', $arquivo)) . '/mini/' . pathinfo($arquivo, PATHINFO_FILENAME) . $extensao;
        if (is_file($mini)) {
            @unlink($mini);
        }
    }
}
