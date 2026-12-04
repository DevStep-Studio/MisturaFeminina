<?php
declare(strict_types=1);

/**
 * Mistura Feminina - Dynamic SEO & SPA Gateway
 *
 * Entrega metadados dinâmicos (Title, Description, Canonical estrita, Robots, OpenGraph,
 * Twitter Cards e Schema.org JSON-LD estruturado), códigos HTTP corretos (200/301/404/410)
 * e conteúdo semântico pré-renderizado diretamente no primeiro GET para robôs de busca
 * (Googlebot, Bing, redes sociais) e navegadores.
 *
 * Garante:
 * - Canonicalização de host (www -> apex HTTPS) e rotas legadas OpenCart (301/410)
 * - Separação estrita entre páginas públicas indexáveis e rotas privadas/busca/filtros (noindex)
 * - Redirecionamento 301 via tabela slug_redirects e mapa legado
 * - Retorno HTTP 404 real para páginas/produtos/categorias inexistentes (sem Soft 404)
 * - Compatibilidade total com a hidratação do SolidJS SPA sem duplicação de tags no <head>
 */

$baseUrl = 'https://misturafeminina.com.br';
$brandName = 'Mistura Feminina Cosméticos';

// 0. Canonicalização de host (salvaguarda em PHP caso .htaccess/proxy encaminhe www.)
$httpHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
if ($httpHost === 'www.misturafeminina.com.br') {
    $targetUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    header('Location: ' . $baseUrl . $targetUri, true, 301);
    exit;
}

$htmlFile = __DIR__ . '/index.html';
if (!file_exists($htmlFile)) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Site temporariamente em atualização.';
    exit;
}

$rawHtml = (string) file_get_contents($htmlFile);

$requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$rawPath = (string) (parse_url($requestUri, PHP_URL_PATH) ?: '/');
$path = '/' . ltrim($rawPath, '/');
if ($path !== '/' && str_ends_with($path, '/')) {
    $path = rtrim($path, '/');
}

// Helper para sanitizar strings
function mf_clean_str(?string $str): string {
    if ($str === null) return '';
    $clean = strip_tags($str);
    $clean = html_entity_decode($clean, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/\s+/', ' ', $clean) ?? '');
}

// Conexão resiliente ao MySQL com cache
function mf_get_pdo(): ?PDO {
    static $initialized = false;
    static $pdo = null;
    if ($initialized) return $pdo;
    $initialized = true;

    $envPath = dirname(__DIR__) . '/backend/.env';
    if (!file_exists($envPath)) {
        return null;
    }

    $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!$lines) return null;

    $cfg = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line && $line[0] !== '#' && strpos($line, '=') !== false) {
            list($k, $v) = explode('=', $line, 2);
            $cfg[trim($k)] = trim(trim($v), '"\'');
        }
    }

    try {
        $host = $cfg['DB_HOST'] ?? '127.0.0.1';
        $port = $cfg['DB_PORT'] ?? '3306';
        $dbname = $cfg['DB_DATABASE'] ?? 'misturafeminina';
        $user = $cfg['DB_USERNAME'] ?? 'root';
        $pass = $cfg['DB_PASSWORD'] ?? '';

        $pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 3,
        ]);
        return $pdo;
    } catch (Throwable) {
        return null;
    }
}

// Helper para cache em disco (10 minutos)
function mf_cache_get_or_set(string $key, callable $callback): mixed {
    $cacheDir = __DIR__ . '/.seo_cache';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0755, true);
    }
    $cacheFile = $cacheDir . '/' . md5($key) . '.json';
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile) < 600)) {
        $raw = @file_get_contents($cacheFile);
        if ($raw !== false) {
            $decoded = @json_decode($raw, true);
            if (is_array($decoded) && array_key_exists('v', $decoded)) {
                return $decoded['v'];
            }
        }
    }

    $val = $callback();
    if ($val !== '__DB_UNAVAILABLE__') {
        @file_put_contents($cacheFile, json_encode(['v' => $val], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    return $val;
}

function mf_send_gone_page(string $brandName, string $baseUrl, string $heading, string $message): never {
    http_response_code(410);
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: public, max-age=3600');
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"><title>'
        . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . ' | ' . htmlspecialchars($brandName, ENT_QUOTES, 'UTF-8')
        . '</title><meta name="robots" content="noindex, nofollow"></head>'
        . '<body style="font-family:sans-serif;text-align:center;padding:50px 20px;color:#18181b;">'
        . '<h1>' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h1>'
        . '<p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p style="margin-top:20px;"><a href="' . htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') . '/" style="color:#93509e;text-decoration:none;font-weight:bold;">Ir para a página inicial da Mistura Feminina</a>'
        . ' &middot; <a href="' . htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') . '/categorias" style="color:#93509e;text-decoration:none;font-weight:bold;">Ver categorias</a></p>'
        . '</body></html>';
    exit;
}

function mf_lookup_slug_redirect(PDO $pdo, string $entityType, string $oldSlug): ?string {
    try {
        $stmt = $pdo->prepare('SELECT new_slug FROM slug_redirects WHERE entity_type = ? AND old_slug = ? LIMIT 1');
        $stmt->execute([$entityType, $oldSlug]);
        $row = $stmt->fetch();
        return ($row && !empty($row['new_slug'])) ? (string) $row['new_slug'] : null;
    } catch (Throwable) {
        return null;
    }
}

// 1. Redirecionamento de /home e /index.php sem parâmetros legados
if ($path === '/home') {
    header('Location: ' . $baseUrl . '/', true, 301);
    exit;
}

// 2. Interceptação abrangente de rotas legadas do OpenCart (/index.php?route=... ou ?product_id=... ou /index.php)
if ($path === '/index.php' || isset($_GET['route']) || isset($_GET['product_id'])) {
    $legacyRoute = strtolower(trim((string) ($_GET['route'] ?? '')));
    $legacyProductId = isset($_GET['product_id']) ? (int) $_GET['product_id'] : null;

    if ($legacyRoute === 'common/home' || ($legacyRoute === '' && $legacyProductId === null)) {
        header('Location: ' . $baseUrl . '/', true, 301);
        exit;
    }

    if ($legacyRoute === 'product/product' || $legacyProductId !== null) {
        // IDs do OpenCart NÃO correspondem aos IDs da loja nova (consultar products.id mandava
        // para produtos sem relação). Só redireciona quando há equivalente real conferido pelo nome;
        // os demais produtos antigos recebem 410.
        $opencartProductMap = [
            54 => 'cola-lanell-30-ml-para-cilios',       // Cola Hair Bonding Lanell 30ml
            56 => 'cola-tek-bond-793-20-g',              // Tek Bond 20g
            59 => 'fita-micropore-para-cilios',          // Fita Micropore de Proteção para Extensão de Cílios
            60 => 'fita-transpore-para-cilios',          // Fita Transpore de Proteção para Extensão de Cílios
            63 => 'escovinha-para-cilios-50-unidades',   // Escovinha Descartável para Cílios - 50 und.
            66 => 'lixa-bloco-polidora',                 // Lixa Polidora em Bloco para Unhas
            69 => 'lixa-mini-buff-bella-rosa-100180',    // Mini Lixa Buffer para Polimento Bella Rosa
            71 => 'acetona-stork',                       // Acetona Stork 500ml
            72 => 'acetona-stork',                       // Acetona Stork 200ml
            73 => 'acetona-stork',                       // Acetona Stork 100ml
            74 => 'henna-para-sobrancelhas-la-benig-25-g', // Henna La Benig Alta Fixação Profissional 3g - Preto
            76 => 'henna-para-sobrancelhas-la-benig-25-g', // Henna La Benig Alta Fixação Profissional 3g - Castanho Médio
            77 => 'henna-para-sobrancelhas-la-benig-25-g', // Henna La Benig Alta Fixação Profissional 3g - Castanho Claro
            80 => 'algodao-apolo',                       // Algodão Hidrófilo Apolo 25g
            81 => 'algodao-apolo',                       // Algodão Hidrófilo Apolo 50g
            82 => 'algodao-apolo',                       // Algodão Hidrófilo Apolo 100g
            84 => 'alicate-de-cuticula-mundial-522',     // Alicate de Cutícula 522 Classic Mundial
            85 => 'alicate-de-cuticula-mundial-777',     // Alicate de Cutícula 777 Professional Aço Inox Mundial
            86 => 'alicate-de-cuticula-mundial-722',     // Alicate de Cutícula 722 Professional Mundial
            133 => 'tips-blender-any-lovy-10-ml',         // Tip Blender AnyLovy 10ml
            134 => 'ultra-bond-any-lovy-10-ml',           // Ultrabond AnyLovy 10ml
            137 => 'regulador-de-ph-any-lovy-10-ml',      // Regulador de pH AnyLovy 10ml
            138 => 'base-em-gel-any-lovy-9-g',            // Base Gel AnyLovy 10ml
            139 => 'prep-any-lovy-120-ml',                // Prep AnyLovy 120ml
            140 => 'top-coat-any-lovy-9-g',               // Top Coat AnyLovy 9g
            141 => 'base-em-gel-fiber-any-lovy-9-g',      // Base Gel Fiber AnyLovy 9g
        ];
        $targetSlug = $opencartProductMap[$legacyProductId ?? 0] ?? null;

        if ($targetSlug) {
            header('Location: ' . $baseUrl . '/produto/' . rawurlencode($targetSlug), true, 301);
            exit;
        }

        mf_send_gone_page(
            $brandName,
            $baseUrl,
            'Produto Descontinuado',
            'Este produto não está mais disponível em nosso catálogo.'
        );
    }

    if ($legacyRoute === 'product/category') {
        // path do OpenCart (ex.: 59_83) -> categoria nova equivalente; usa o último nível.
        $opencartCategoryMap = [
            '59' => 'unhas',                 // Unhas
            '83' => 'alongamento-unhas',     // Alongamento
            '78' => 'acetona',               // Removedores de Esmalte
            '84' => 'prep',                  // Preparadores
            '70' => 'cilios-e-sobrancelhas', // Henna (henna de sobrancelha)
        ];
        $legacyPath = (string) ($_GET['path'] ?? '');
        $pathParts = array_values(array_filter(explode('_', $legacyPath), 'strlen'));
        $leaf = $pathParts ? end($pathParts) : '';
        if ($leaf !== '' && isset($opencartCategoryMap[$leaf])) {
            header('Location: ' . $baseUrl . '/categoria/' . $opencartCategoryMap[$leaf], true, 301);
            exit;
        }
        if ($legacyPath === '') {
            header('Location: ' . $baseUrl . '/categorias', true, 301);
            exit;
        }
        // Categorias sem equivalente (ex.: Cera, Depilação): linha descontinuada.
        mf_send_gone_page(
            $brandName,
            $baseUrl,
            'Categoria Descontinuada',
            'Esta categoria não faz mais parte do nosso catálogo.'
        );
    }

    if ($legacyRoute === 'information/contact') {
        header('Location: ' . $baseUrl . '/contato', true, 301);
        exit;
    }

    if ($legacyRoute === 'product/manufacturer' || $legacyRoute === 'product/manufacturer.info') {
        header('Location: ' . $baseUrl . '/marcas', true, 301);
        exit;
    }

    // Todas as demais rotas legadas OpenCart (product/search, product/catalog, product/compare,
    // information/information, account/*, checkout/*, etc.): HTTP 410 Gone + noindex definitivo
    mf_send_gone_page(
        $brandName,
        $baseUrl,
        'Página Descontinuada',
        'Este endereço pertence à versão anterior da loja e foi removido permanentemente.'
    );
}

// 3. Redirecionamento /institucional/{slug} -> /{slug} (compatibilidade com links externos/GMC)
if (preg_match('#^/institucional/([a-zA-Z0-9_\-]+)$#', $path, $instMatch)) {
    $instSlug = strtolower($instMatch[1]);
    $knownInstitutional = ['sobre', 'duvidas', 'pagamento', 'entrega', 'trocas-e-devolucoes', 'privacidade', 'termos', 'contato'];
    if (in_array($instSlug, $knownInstitutional, true)) {
        header('Location: ' . $baseUrl . '/' . $instSlug, true, 301);
        exit;
    }
    $pdo = mf_get_pdo();
    if ($pdo) {
        try {
            $stmt = $pdo->prepare('SELECT slug FROM content_pages WHERE slug = ? AND is_published = 1 LIMIT 1');
            $stmt->execute([$instSlug]);
            if ($stmt->fetch()) {
                header('Location: ' . $baseUrl . '/' . rawurlencode($instSlug), true, 301);
                exit;
            }
        } catch (Throwable) {}
    }
}

// 4. Classificação de rotas e metadados dinâmicos
$canonicalUrl = $baseUrl . ($path === '/' ? '/' : $path);
$httpStatus = 200;
$robotsDirective = 'index, follow';
$seoTitle = 'Mistura Feminina Cosméticos | Esmaltes em Gel, Alongamento e Beleza';
$seoDescription = 'Loja de cosméticos e produtos para unhas: esmaltes em gel, géis construtores, moldes F1, lixas, cabines e acessórios profissionais com entrega rápida.';
$seoImage = $baseUrl . '/og-cover.png';
$seoType = 'website';
$schemas = [];
$semanticBody = '';
$isProduct = false;
$productPrice = null;

// Parâmetros de filtro/busca que geram duplicatas facetas (não devem ser indexados)
$filterParams = ['q', 'collection', 'sort', 'min_price', 'max_price', 'brand', 'brands', 'category', 'categories', 'in_stock'];
$hasFilterParams = false;
foreach ($filterParams as $fp) {
    if (isset($_GET[$fp]) && $_GET[$fp] !== '') {
        $hasFilterParams = true;
        break;
    }
}
if (!$hasFilterParams && isset($_GET['page']) && (int) $_GET['page'] > 1) {
    $hasFilterParams = true;
}
if (!$hasFilterParams) {
    foreach ($_GET as $paramKey => $paramVal) {
        if (str_starts_with((string) $paramKey, 'attr_') && is_string($paramVal) && trim($paramVal) !== '') {
            $hasFilterParams = true;
            break;
        }
    }
}

// Prefixos privados, transacionais, conta, busca e utilitários (SEMPRE noindex, nofollow)
$privateExact = [
    '/checkout',
    '/carrinho',
    '/favoritos',
    '/minha-conta',
    '/minha-reposicao',
    '/buscar',
    '/entrar',
    '/login',
    '/cadastro',
    '/forgot-password',
    '/reset-password',
    '/rastrear-pedido',
    '/app',
    '/admin',
    '/dashboard',
    '/403',
    '/404',
];
$privatePrefixes = [
    '/admin/',
    '/dashboard/',
    '/app/',
    '/pedido/',
    '/checkout/',
    '/carrinho/',
];

$isPrivateRoute = in_array($path, $privateExact, true);
if (!$isPrivateRoute) {
    foreach ($privatePrefixes as $prefix) {
        if (str_starts_with($path, $prefix)) {
            $isPrivateRoute = true;
            break;
        }
    }
}

// Redirecionamentos estáticos de categorias legadas (alinhados a categoryRedirects.ts e CatalogController)
$legacyCategoryRedirects = [
    'cabines-e-estufas' => '/categoria/cabines-uv-led',
    'cabines' => '/categoria/cabines-uv-led',
    'maquinarios-cabines-e-estufas' => '/categoria/cabines-uv-led',
    'motores-lixadeiras' => '/categoria/maquinarios',
    'luminarias-e-lampadas' => '/categoria/luminarias',
    // Categorias duplicadas unificadas em 04/12/2026 (mesmo conteúdo da categoria destino)
    'extratores' => '/categoria/cuidados-com-a-pele',
    'espatulas' => '/categoria/bisturi-espatulas',
    'acessorios-pro' => '/categoria/maquinarios',
    'unhas-e-esmalteria' => '/categoria/acessorios',
    'esmaltes-em-gel' => '/categoria/esmalte-em-gel',
];

// Redirecionamentos 301 de produtos simples unificados em produtos variáveis ativos (alinhados a CatalogController)
$legacyProductRedirects = [
    'unhas-posticas-bailarina-kaisa-transparente' => '/produto/unhas-posticas-bailarina-kaisa',
    'unhas-posticas-bailarina-kaisa-leitosa' => '/produto/unhas-posticas-bailarina-kaisa',
    'unhas-posticas-shoyy-leitosa' => '/produto/unhas-posticas-shoyy',
    'unhas-posticas-shoyy-transparente' => '/produto/unhas-posticas-shoyy',
    'pincel-para-gel-no-2' => '/produto/pincel-para-gel',
    'pincel-para-gel-no-4' => '/produto/pincel-para-gel',
    'pincel-para-gel-no-6' => '/produto/pincel-para-gel',
    'algodao-apolo-250-g' => '/produto/algodao-apolo',
    'algodao-apolo-500-g' => '/produto/algodao-apolo',
    'algodao-em-disco-apolo-35-g' => '/produto/algodao-em-disco-apolo',
    'algodao-em-disco-apolo-70-g' => '/produto/algodao-em-disco-apolo',
    'acetona-radar-100-ml' => '/produto/acetona-radar',
    'acetona-radar-200-ml' => '/produto/acetona-radar',
    'acetona-radar-500-ml' => '/produto/acetona-radar',
    'acetona-stork-100-ml' => '/produto/acetona-stork',
    'acetona-stork-200-ml' => '/produto/acetona-stork',
    'acetona-stork-500-ml' => '/produto/acetona-stork',
    'removedor-de-esmalte-sem-acetona-stork-100-ml' => '/produto/removedor-de-esmalte-sem-acetona-stork',
    'removedor-de-esmalte-sem-acetona-stork-200-ml' => '/produto/removedor-de-esmalte-sem-acetona-stork',
    'removedor-de-esmalte-sem-acetona-stork-500-ml' => '/produto/removedor-de-esmalte-sem-acetona-stork',
    'porta-acetona-pequeno' => '/produto/porta-acetona',
    'porta-acetona-grande' => '/produto/porta-acetona',
    'molde-f1-kaisa-quadrada' => '/produto/molde-f1-kaisa',
    'molde-f1-kaisa-bailarina' => '/produto/molde-f1-kaisa',
    'molde-f1-kaisa-modelos-diversos' => '/produto/molde-f1-kaisa',
    'molde-f1-kaisa-mandorla' => '/produto/molde-f1-kaisa',
    'gel-any-lovy-cover-nude' => '/produto/gel-any-lovy',
    'gel-any-lovy-natural' => '/produto/gel-any-lovy',
    'gel-any-lovy-nude' => '/produto/gel-any-lovy',
    'gel-any-lovy-base' => '/produto/gel-any-lovy',
    'gel-any-lovy-cover' => '/produto/gel-any-lovy',
    'cilios-tufinho-8-mm' => '/produto/cilios-tufinho',
    'cilios-tufinho-10-mm' => '/produto/cilios-tufinho',
    'cilios-tufinho-12-mm' => '/produto/cilios-tufinho',
    'cilios-tufinho-14-mm' => '/produto/cilios-tufinho',
    'cilios-new-show-30p40p50p-10-mm' => '/produto/cilios-new-show-30p-40p-50p',
    'cilios-new-show-30p40p50p-12-mm' => '/produto/cilios-new-show-30p-40p-50p',
    'cilios-new-show-30p40p50p-14-mm' => '/produto/cilios-new-show-30p-40p-50p',
];

// Guias oficiais (alinhados a nailGuidesData.ts)
$nailGuides = [
    'alongamento-unhas-em-gel-guia-completo' => [
        'title' => 'Alongamento de Unhas em Gel: Diferenças entre Tip, Fibra e Molde F1 | Mistura Feminina',
        'desc' => 'Descubra as vantagens e indicações do gel na tip, fibra de vidro e moldes F1 dual form, além do passo a passo seguro para preservar a saúde da lâmina natural.',
        'published' => '2026-11-26',
    ],
    'esmaltacao-em-gel-passo-a-passo' => [
        'title' => 'Esmaltação em Gel Passo a Passo: Como Evitar Descolamento e Bolhas | Mistura Feminina',
        'desc' => 'Aprenda o protocolo profissional de esmaltação em gel para manicures: preparação da lâmina, selamento de pontas, tempo de cabine e finalização espelhada.',
        'published' => '2026-11-26',
    ],
    'como-escolher-lixas-e-brocas' => [
        'title' => 'Como Escolher Lixas e Brocas para Unhas: Gramaturas e Materiais | Mistura Feminina',
        'desc' => 'Guia técnico sobre gramaturas de lixas (100/180, bloco polidor) e tipos de brocas de cerâmica, tungstênio e diamantadas para acabamento seguro.',
        'published' => '2026-11-26',
    ],
    'cuidados-e-higiene-de-alicates-e-cutelaria' => [
        'title' => 'Cuidados, Afiação e Esterilização de Alicates de Cutícula e Cutelaria | Mistura Feminina',
        'desc' => 'Saiba como conservar, limpar e esterilizar alicates de inox e espátulas para prolongar o corte e garantir biossegurança no estúdio.',
        'published' => '2026-11-26',
    ],
];

// Rotas públicas estáticas conhecidas
$staticMeta = [
    '/' => [
        'title' => 'Mistura Feminina Cosméticos | Esmaltes em Gel, Alongamento e Beleza',
        'desc' => 'Loja de cosméticos e produtos para unhas: esmaltes em gel, géis construtores, moldes F1, lixas, cabines e acessórios profissionais com entrega rápida.',
    ],
    '/categorias' => [
        'title' => 'Todas as Categorias | Mistura Feminina Cosméticos',
        'desc' => 'Navegue pelo catálogo completo de produtos para unhas, cosméticos, esmaltes em gel, maquinários e beleza profissional na Mistura Feminina.',
    ],
    '/marcas' => [
        'title' => 'Marcas Oficiais de Cosméticos e Unhas | Mistura Feminina',
        'desc' => 'Conheça todas as marcas profissionais parceiras disponíveis na Mistura Feminina Cosméticos.',
    ],
    '/promocoes' => [
        'title' => 'Promoções e Ofertas Especiais | Mistura Feminina',
        'desc' => 'Descontos imperdíveis em esmaltes em gel, cabines, géis construtores e acessórios para manicure.',
    ],
    '/novidades' => [
        'title' => 'Lançamentos e Novidades | Mistura Feminina Cosméticos',
        'desc' => 'Confira os lançamentos mais recentes em produtos profissionais para nail designers, alongamento e cuidados com as unhas na Mistura Feminina.',
    ],
    '/profissionais' => [
        'title' => 'Para Salões, Manicures e Revendedoras | Mistura Feminina Cosméticos',
        'desc' => 'Compre como profissional: lista de reposição, recompra em um clique, atacado por quantidade e atendimento comercial para salões, manicures, nail e lash designers e revendedoras.',
    ],
    '/atacado' => [
        'title' => 'Venda no Atacado e Preço por Quantidade | Mistura Feminina',
        'desc' => 'Condições exclusivas de atacado para revendedoras, salões de beleza e profissionais da estética de unhas.',
    ],
    '/contato' => [
        'title' => 'Atendimento e Fale Conosco | Mistura Feminina',
        'desc' => 'Entre em contato com nossa equipe de suporte pelo WhatsApp ou e-mail. Horário comercial de segunda a sexta.',
    ],
    '/guia' => [
        'title' => 'Guia e Dicas de Unhas para Profissionais | Mistura Feminina',
        'desc' => 'Guias práticos sobre alongamento em gel, esmaltação em gel, lixas, brocas e cuidados de cutelaria para nail designers e manicures.',
    ],
];

if ($isPrivateRoute) {
    $robotsDirective = 'noindex, nofollow';
    if ($path === '/404') {
        $httpStatus = 404;
        $seoTitle = 'Página não encontrada | Mistura Feminina';
        $seoDescription = 'O endereço solicitado não está disponível.';
    } elseif ($path === '/403') {
        $httpStatus = 403;
        $seoTitle = 'Acesso negado | Mistura Feminina';
        $seoDescription = 'Você não tem permissão para acessar esta página.';
    } else {
        $seoTitle = 'Mistura Feminina Cosméticos';
        $seoDescription = 'Área operacional e de atendimento da Mistura Feminina Cosméticos.';
    }
}
// Rota: /produto/{slug}
elseif (preg_match('#^/produto/([a-zA-Z0-9_\-]+)$#', $path, $matches)) {
    $slug = strtolower($matches[1]);
    if (isset($legacyProductRedirects[$slug])) {
        header('Location: ' . $baseUrl . $legacyProductRedirects[$slug], true, 301);
        exit;
    }
    $prodData = mf_cache_get_or_set('prod_v3_' . $slug, function () use ($slug) {
        $pdo = mf_get_pdo();
        if (!$pdo) return '__DB_UNAVAILABLE__';
        try {
            $stmt = $pdo->prepare('
                SELECT p.id, p.name, p.slug, p.sku, p.gtin, p.price_cents, p.promo_price_cents,
                       p.short_description, p.description, p.seo_title, p.seo_description,
                       p.is_active, pi.path as primary_image
                FROM products p
                LEFT JOIN product_images pi ON pi.product_id = p.id AND pi.is_primary = 1
                WHERE p.slug = ? AND p.is_active = 1 AND p.deleted_at IS NULL
                LIMIT 1
            ');
            $stmt->execute([$slug]);
            $p = $stmt->fetch();
            if (!$p) {
                $redir = mf_lookup_slug_redirect($pdo, 'product', $slug);
                if ($redir) {
                    return ['__redirect' => '/produto/' . rawurlencode($redir)];
                }
                return null;
            }

            $stmtCat = $pdo->prepare('
                SELECT c.id, c.name, c.slug
                FROM categories c
                JOIN category_product cp ON cp.category_id = c.id
                WHERE cp.product_id = ?
                ORDER BY c.parent_id ASC
            ');
            $stmtCat->execute([$p['id']]);
            $cats = $stmtCat->fetchAll();

            $stmtStock = $pdo->prepare('
                SELECT COALESCE(SUM(stock_qty - reserved_qty), 0) as available_stock
                FROM product_variants
                WHERE product_id = ? AND is_active = 1
            ');
            $stmtStock->execute([$p['id']]);
            $stock = (int) $stmtStock->fetchColumn();

            $related = [];
            if (!empty($cats)) {
                $catIds = array_map(static fn ($c) => (int) $c['id'], $cats);
                $ph = implode(',', array_fill(0, count($catIds), '?'));
                $stmtRel = $pdo->prepare("
                    SELECT DISTINCT p2.name, p2.slug
                    FROM products p2
                    JOIN category_product cp2 ON cp2.product_id = p2.id
                    WHERE cp2.category_id IN ({$ph}) AND p2.id != ? AND p2.is_active = 1 AND p2.deleted_at IS NULL
                    ORDER BY p2.id ASC
                    LIMIT 6
                ");
                $stmtRel->execute([...$catIds, (int) $p['id']]);
                $related = $stmtRel->fetchAll();
            }

            $p['categories'] = $cats;
            $p['available_stock'] = $stock;
            $p['related_products'] = $related;
            return $p;
        } catch (Throwable) {
            return '__DB_UNAVAILABLE__';
        }
    });

    if (is_array($prodData) && isset($prodData['__redirect'])) {
        header('Location: ' . $baseUrl . $prodData['__redirect'], true, 301);
        exit;
    } elseif ($prodData === null) {
        $httpStatus = 404;
        $robotsDirective = 'noindex, nofollow';
        $seoTitle = 'Produto não encontrado | Mistura Feminina';
        $seoDescription = 'O produto solicitado não está disponível em nosso catálogo.';
    } elseif (is_array($prodData)) {
        $isProduct = true;
        $seoType = 'product';
        $prodName = mf_clean_str($prodData['name']);
        $catName = !empty($prodData['categories']) ? mf_clean_str($prodData['categories'][count($prodData['categories']) - 1]['name']) : 'Beleza e Unhas';

        if (!empty($prodData['seo_title'])) {
            $seoTitle = mf_clean_str($prodData['seo_title']);
            if (!str_contains(strtolower($seoTitle), 'mistura feminina')) {
                $seoTitle .= ' | Mistura Feminina';
            }
        } else {
            $seoTitle = "{$prodName} - {$catName} | Mistura Feminina";
        }

        if (!empty($prodData['seo_description'])) {
            $seoDescription = mf_clean_str($prodData['seo_description']);
        } elseif (!empty($prodData['short_description'])) {
            $seoDescription = mf_clean_str($prodData['short_description']);
        } else {
            $cleanDesc = mf_clean_str($prodData['description']);
            if (mb_strlen($cleanDesc) > 30) {
                $seoDescription = mb_substr($cleanDesc, 0, 160) . '...';
            } else {
                $seoDescription = "Compre {$prodName} na Mistura Feminina Cosméticos. Qualidade profissional para nail designers e manicures com envio rápido para todo o Brasil.";
            }
        }

        if (!empty($prodData['primary_image'])) {
            $img = $prodData['primary_image'];
            $seoImage = str_starts_with($img, 'http') ? $img : $baseUrl . '/' . ltrim($img, '/');
        }

        $effectiveCents = (!empty($prodData['promo_price_cents']) && (int) $prodData['promo_price_cents'] < (int) $prodData['price_cents'])
            ? (int) $prodData['promo_price_cents']
            : (int) $prodData['price_cents'];
        $productPrice = number_format($effectiveCents / 100, 2, '.', '');
        $inStock = ((int) $prodData['available_stock']) > 0;

        $productSchema = [
            '@context' => 'https://schema.org/',
            '@type' => 'Product',
            'name' => $prodName,
            'image' => [$seoImage],
            'description' => $seoDescription,
            'sku' => $prodData['sku'] ?: ('MF-' . $prodData['id']),
            'brand' => [
                '@type' => 'Brand',
                'name' => 'Mistura Feminina',
            ],
            'offers' => [
                '@type' => 'Offer',
                'url' => $canonicalUrl,
                'priceCurrency' => 'BRL',
                'price' => $productPrice,
                'priceValidUntil' => ((int) date('Y') + 1) . '-12-31',
                'itemCondition' => 'https://schema.org/NewCondition',
                'availability' => $inStock ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                'seller' => [
                    '@type' => 'Organization',
                    'name' => $brandName,
                ],
            ],
        ];

        if (!empty($prodData['gtin']) && preg_match('/^\d{8,14}$/', trim($prodData['gtin']))) {
            $productSchema['gtin'] = trim($prodData['gtin']);
        }

        $schemas[] = $productSchema;

        $breadcrumbElements = [
            [
                '@type' => 'ListItem',
                'position' => 1,
                'name' => 'Início',
                'item' => $baseUrl . '/',
            ],
        ];
        $pos = 2;
        if (!empty($prodData['categories'])) {
            foreach ($prodData['categories'] as $c) {
                $breadcrumbElements[] = [
                    '@type' => 'ListItem',
                    'position' => $pos++,
                    'name' => mf_clean_str($c['name']),
                    'item' => $baseUrl . '/categoria/' . $c['slug'],
                ];
            }
        }
        $breadcrumbElements[] = [
            '@type' => 'ListItem',
            'position' => $pos,
            'name' => $prodName,
            'item' => $canonicalUrl,
        ];

        $schemas[] = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $breadcrumbElements,
        ];

        $priceFmt = 'R$ ' . number_format($effectiveCents / 100, 2, ',', '.');
        $stockBadge = $inStock ? '<span style="color:#059669;font-weight:bold;">Em Estoque (Pronta Entrega)</span>' : '<span style="color:#dc2626;font-weight:bold;">Indisponível no momento</span>';

        $relatedHtml = '';
        if (!empty($prodData['related_products'])) {
            $relLinks = [];
            foreach ($prodData['related_products'] as $rel) {
                $relLinks[] = '<li><a href="/produto/' . htmlspecialchars($rel['slug'], ENT_QUOTES, 'UTF-8') . '" style="color:#93509E;">' . htmlspecialchars(mf_clean_str($rel['name']), ENT_QUOTES, 'UTF-8') . '</a></li>';
            }
            $relatedHtml = '<section style="margin-top:20px;"><h2 style="font-size:18px;font-weight:bold;margin:0 0 8px 0;">Produtos relacionados</h2><ul>' . implode('', $relLinks) . '</ul></section>';
        }

        $semanticBody = '
        <article style="max-width:860px;margin:30px auto;padding:24px;font-family:sans-serif;color:#18181b;line-height:1.6;">
            <nav aria-label="Navegação Estrutural" style="font-size:13px;color:#71717a;margin-bottom:16px;">
                <a href="/" style="color:#93509E;text-decoration:none;">Início</a> &gt; ' .
                (!empty($prodData['categories']) ? '<a href="/categoria/' . htmlspecialchars($prodData['categories'][0]['slug']) . '" style="color:#93509E;text-decoration:none;">' . htmlspecialchars($prodData['categories'][0]['name']) . '</a> &gt; ' : '') .
                '<span>' . htmlspecialchars($prodName) . '</span>
            </nav>
            <h1 style="font-size:26px;font-weight:bold;margin:0 0 12px 0;color:#18181b;">' . htmlspecialchars($prodName) . '</h1>
            <p style="font-size:13px;color:#71717a;margin:0 0 16px 0;">SKU: <span>' . htmlspecialchars($prodData['sku'] ?? 'N/A') . '</span></p>
            <div style="margin-bottom:20px;font-size:24px;font-weight:bold;color:#059669;">
                ' . $priceFmt . '
                <div style="font-size:14px;margin-top:4px;">' . $stockBadge . '</div>
            </div>
            <div style="font-size:15px;color:#3f3f46;margin-bottom:24px;">
                <p><strong>' . htmlspecialchars($seoDescription, ENT_QUOTES, 'UTF-8') . '</strong></p>
                ' . preg_replace('#</?noscript\b[^>]*>#i', '', (string) ($prodData['description'] ?? '')) . '
            </div>
            <div style="padding:16px;background:#faf5ff;border:1px solid #e9d5ff;border-radius:12px;font-size:14px;color:#581c87;">
                <strong>Mistura Feminina Cosméticos:</strong> Atendimento especializado para manicures e nail designers. Compre online com segurança e envio para todo o Brasil.
            </div>
            ' . $relatedHtml . '
        </article>';
    }
}
// Rota: /categoria/{slug}
elseif (preg_match('#^/categoria/([a-zA-Z0-9_\-]+)$#', $path, $matches)) {
    $slug = strtolower($matches[1]);
    if (isset($legacyCategoryRedirects[$slug])) {
        header('Location: ' . $baseUrl . $legacyCategoryRedirects[$slug], true, 301);
        exit;
    }

    $catData = mf_cache_get_or_set('cat_v4_' . $slug, function () use ($slug) {
        $pdo = mf_get_pdo();
        if (!$pdo) return '__DB_UNAVAILABLE__';
        try {
            $stmt = $pdo->prepare('SELECT id, parent_id, name, slug, description, seo_title, seo_description FROM categories WHERE slug = ? AND is_active = 1 LIMIT 1');
            $stmt->execute([$slug]);
            $cat = $stmt->fetch();
            if ($cat && $cat['parent_id'] !== null) {
                $stmtPar = $pdo->prepare('SELECT name, slug FROM categories WHERE id = ? AND is_active = 1 LIMIT 1');
                $stmtPar->execute([(int) $cat['parent_id']]);
                $cat['parent'] = $stmtPar->fetch() ?: null;
            }
            if (!$cat) {
                $redir = mf_lookup_slug_redirect($pdo, 'category', $slug);
                if ($redir) {
                    return ['__redirect' => '/categoria/' . rawurlencode($redir)];
                }
                return null;
            }

            // Calcula produtos ativos na categoria e em toda a subárvore
            $allCats = $pdo->query('SELECT id, parent_id, name, slug FROM categories WHERE is_active = 1')->fetchAll();
            $childrenByParent = [];
            $directChildren = [];
            foreach ($allCats as $row) {
                if ($row['parent_id'] !== null) {
                    $childrenByParent[(int) $row['parent_id']][] = (int) $row['id'];
                    if ((int) $row['parent_id'] === (int) $cat['id']) {
                        $directChildren[] = ['name' => $row['name'], 'slug' => $row['slug']];
                    }
                }
            }
            $subtreeIds = [];
            $queue = [(int) $cat['id']];
            $visited = [];
            while ($queue) {
                $curr = array_shift($queue);
                if (isset($visited[$curr])) continue;
                $visited[$curr] = true;
                $subtreeIds[] = $curr;
                foreach ($childrenByParent[$curr] ?? [] as $childId) {
                    $queue[] = $childId;
                }
            }
            $placeholders = implode(',', array_fill(0, count($subtreeIds), '?'));
            $stmtCnt = $pdo->prepare("
                SELECT COUNT(DISTINCT cp.product_id)
                FROM category_product cp
                JOIN products p ON p.id = cp.product_id
                WHERE cp.category_id IN ({$placeholders}) AND p.is_active = 1 AND p.deleted_at IS NULL
            ");
            $stmtCnt->execute($subtreeIds);
            $cat['subtree_products_count'] = (int) $stmtCnt->fetchColumn();

            $stmtProds = $pdo->prepare("
                SELECT DISTINCT p.id, p.name, p.slug, p.price_cents, p.promo_price_cents
                FROM products p
                JOIN category_product cp ON cp.product_id = p.id
                WHERE cp.category_id IN ({$placeholders}) AND p.is_active = 1 AND p.deleted_at IS NULL
                ORDER BY p.is_featured DESC, p.sales_count DESC, p.id ASC
                LIMIT 24
            ");
            $stmtProds->execute($subtreeIds);
            $cat['products'] = $stmtProds->fetchAll();
            $cat['subcategories'] = $directChildren;
            return $cat;
        } catch (Throwable) {
            return '__DB_UNAVAILABLE__';
        }
    });

    if (is_array($catData) && isset($catData['__redirect'])) {
        header('Location: ' . $baseUrl . $catData['__redirect'], true, 301);
        exit;
    } elseif ($catData === null) {
        $httpStatus = 404;
        $robotsDirective = 'noindex, nofollow';
        $seoTitle = 'Categoria não encontrada | Mistura Feminina';
        $seoDescription = 'A categoria solicitada não foi encontrada na Mistura Feminina Cosméticos.';
    } elseif (is_array($catData)) {
        $cName = mf_clean_str($catData['name']);
        $parentCat = (!empty($catData['parent']) && is_array($catData['parent'])) ? $catData['parent'] : null;
        $pName = $parentCat ? mf_clean_str($parentCat['name']) : '';
        // Subcategorias levam o nome do departamento no título/descrição para não duplicar
        // (ex.: "Acessórios" de Unhas x "Acessórios" de Cílios e Sobrancelhas).
        $seoTitle = !empty($catData['seo_title'])
            ? mf_clean_str($catData['seo_title'])
            : ($parentCat
                ? "{$cName} | {$pName} | Mistura Feminina Cosméticos"
                : "{$cName} para Unhas e Beleza | Mistura Feminina Cosméticos");
        $seoDescription = !empty($catData['seo_description'])
            ? mf_clean_str($catData['seo_description'])
            : (!empty($catData['description'])
                ? mf_clean_str($catData['description'])
                : ($parentCat
                    ? "Compre {$cName} da linha {$pName} na Mistura Feminina Cosméticos. Marcas para profissionais com pronta entrega e pagamento facilitado."
                    : "Compre produtos de {$cName} na Mistura Feminina Cosméticos. As melhores marcas para nail designers com pronta entrega e pagamento facilitado."));

        // Categorias sem produtos ativos ou URLs com filtros facetas ficam noindex, follow (evita Soft 404/thin content)
        if ($hasFilterParams || ((int) ($catData['subtree_products_count'] ?? 1)) === 0) {
            $robotsDirective = 'noindex, follow';
        }

        $schemas[] = [
            '@context' => 'https://schema.org',
            '@type' => 'CollectionPage',
            'name' => $cName,
            'description' => $seoDescription,
            'url' => $canonicalUrl,
        ];

        $crumbs = [['Início', $baseUrl . '/'], ['Categorias', $baseUrl . '/categorias']];
        if ($parentCat) {
            $crumbs[] = [$pName, $baseUrl . '/categoria/' . $parentCat['slug']];
        }
        $crumbs[] = [$cName, $canonicalUrl];
        $crumbItems = [];
        foreach ($crumbs as $i => [$cLabel, $cUrl]) {
            $crumbItems[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $cLabel, 'item' => $cUrl];
        }
        $schemas[] = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $crumbItems,
        ];

        $subLinksHtml = '';
        if (!empty($catData['subcategories'])) {
            $subLis = [];
            foreach ($catData['subcategories'] as $sc) {
                $subLis[] = '<li><a href="/categoria/' . htmlspecialchars($sc['slug'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars(mf_clean_str($sc['name']), ENT_QUOTES, 'UTF-8') . '</a></li>';
            }
            $subLinksHtml = '<h2>Subcategorias</h2><ul>' . implode('', $subLis) . '</ul>';
        }

        $prodLinksHtml = '';
        if (!empty($catData['products'])) {
            $lis = [];
            foreach ($catData['products'] as $cp) {
                $eff = (!empty($cp['promo_price_cents']) && (int) $cp['promo_price_cents'] < (int) $cp['price_cents'])
                    ? (int) $cp['promo_price_cents']
                    : (int) $cp['price_cents'];
                $pStr = $eff > 0 ? ' — R$ ' . number_format($eff / 100, 2, ',', '.') : '';
                $lis[] = '<li><a href="/produto/' . htmlspecialchars($cp['slug'], ENT_QUOTES, 'UTF-8') . '" style="color:#93509E;">' . htmlspecialchars(mf_clean_str($cp['name']), ENT_QUOTES, 'UTF-8') . '</a>' . $pStr . '</li>';
            }
            $prodLinksHtml = '<ul>' . implode('', $lis) . '</ul>';
        }
        $semanticBody = '<article style="max-width:860px;margin:30px auto;padding:24px;font-family:sans-serif;color:#18181b;line-height:1.6;">'
            . '<nav aria-label="Navegação Estrutural"><a href="/">Início</a> &gt; <a href="/categorias">Categorias</a> &gt; '
            . ($parentCat ? '<a href="/categoria/' . htmlspecialchars($parentCat['slug'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($pName, ENT_QUOTES, 'UTF-8') . '</a> &gt; ' : '')
            . '<span>' . htmlspecialchars($cName, ENT_QUOTES, 'UTF-8') . '</span></nav>'
            . '<h1>' . htmlspecialchars($cName, ENT_QUOTES, 'UTF-8') . '</h1>'
            . '<p>' . htmlspecialchars($seoDescription, ENT_QUOTES, 'UTF-8') . '</p>'
            . $subLinksHtml
            . $prodLinksHtml
            . '</article>';
    }
}
// Rota: /marca/{slug}
elseif (preg_match('#^/marca/([a-zA-Z0-9_\-]+)$#', $path, $matches)) {
    $slug = strtolower($matches[1]);
    $brandData = mf_cache_get_or_set('brand_v3_' . $slug, function () use ($slug) {
        $pdo = mf_get_pdo();
        if (!$pdo) return '__DB_UNAVAILABLE__';
        try {
            $stmt = $pdo->prepare('SELECT id, name, slug, description, seo_title, seo_description FROM brands WHERE slug = ? AND is_active = 1 LIMIT 1');
            $stmt->execute([$slug]);
            $brand = $stmt->fetch();
            if (!$brand) {
                $redir = mf_lookup_slug_redirect($pdo, 'brand', $slug);
                if ($redir) {
                    return ['__redirect' => '/marca/' . rawurlencode($redir)];
                }
                return null;
            }
            $stmtCnt = $pdo->prepare('SELECT COUNT(*) FROM products WHERE brand_id = ? AND is_active = 1 AND deleted_at IS NULL');
            $stmtCnt->execute([$brand['id']]);
            $brand['products_count'] = (int) $stmtCnt->fetchColumn();
            $stmtProds = $pdo->prepare('SELECT name, slug FROM products WHERE brand_id = ? AND is_active = 1 AND deleted_at IS NULL ORDER BY id ASC LIMIT 24');
            $stmtProds->execute([$brand['id']]);
            $brand['products'] = $stmtProds->fetchAll();
            return $brand;
        } catch (Throwable) {
            return '__DB_UNAVAILABLE__';
        }
    });

    if (is_array($brandData) && isset($brandData['__redirect'])) {
        header('Location: ' . $baseUrl . $brandData['__redirect'], true, 301);
        exit;
    } elseif ($brandData === null) {
        $httpStatus = 404;
        $robotsDirective = 'noindex, nofollow';
        $seoTitle = 'Marca não encontrada | Mistura Feminina';
        $seoDescription = 'A marca solicitada não está disponível em nosso catálogo.';
    } elseif (is_array($brandData)) {
        $bName = mf_clean_str($brandData['name']);
        $seoTitle = !empty($brandData['seo_title'])
            ? mf_clean_str($brandData['seo_title'])
            : "{$bName} | Mistura Feminina Cosméticos";
        $seoDescription = !empty($brandData['seo_description'])
            ? mf_clean_str($brandData['seo_description'])
            : (!empty($brandData['description'])
                ? mf_clean_str($brandData['description'])
                : "Confira a linha de produtos {$bName} na Mistura Feminina Cosméticos com envio rápido para todo o Brasil.");

        if ($hasFilterParams || ((int) ($brandData['products_count'] ?? 1)) === 0) {
            $robotsDirective = 'noindex, follow';
        }

        $schemas[] = [
            '@context' => 'https://schema.org',
            '@type' => 'CollectionPage',
            'name' => $bName,
            'description' => $seoDescription,
            'url' => $canonicalUrl,
        ];

        $bLinks = '';
        if (!empty($brandData['products'])) {
            $lis = [];
            foreach ($brandData['products'] as $bp) {
                $lis[] = '<li><a href="/produto/' . htmlspecialchars($bp['slug'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars(mf_clean_str($bp['name']), ENT_QUOTES, 'UTF-8') . '</a></li>';
            }
            $bLinks = '<ul>' . implode('', $lis) . '</ul>';
        }
        $semanticBody = '<article style="max-width:860px;margin:30px auto;padding:24px;font-family:sans-serif;color:#18181b;line-height:1.6;">'
            . '<nav aria-label="Navegação Estrutural"><a href="/">Início</a> &gt; <a href="/marcas">Marcas</a> &gt; <span>' . htmlspecialchars($bName, ENT_QUOTES, 'UTF-8') . '</span></nav>'
            . '<h1>' . htmlspecialchars($bName, ENT_QUOTES, 'UTF-8') . '</h1>'
            . '<p>' . htmlspecialchars($seoDescription, ENT_QUOTES, 'UTF-8') . '</p>'
            . $bLinks
            . '</article>';
    }
}
// Rota: /guia/{slug}
elseif (preg_match('#^/guia/([a-zA-Z0-9_\-]+)$#', $path, $matches)) {
    $guideSlug = strtolower($matches[1]);
    if (isset($nailGuides[$guideSlug])) {
        $g = $nailGuides[$guideSlug];
        $seoType = 'article';
        $seoTitle = $g['title'];
        $seoDescription = $g['desc'];
        $schemas[] = [
            '@context' => 'https://schema.org',
            '@type' => 'Article',
            'headline' => $g['title'],
            'description' => $g['desc'],
            'url' => $canonicalUrl,
            'datePublished' => $g['published'],
            'publisher' => [
                '@type' => 'Organization',
                'name' => $brandName,
            ],
        ];
        // Conteúdo completo do guia (gerado no build a partir de nailGuidesData.ts).
        $raw = @file_get_contents(__DIR__ . '/seo-guides.json');
        $guideFull = $raw ? (json_decode($raw, true) ?: []) : [];
        $full = $guideFull[$guideSlug] ?? null;
        $esc = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $bodyHtml = '<p>' . $esc($g['desc']) . '</p>';
        if ($full) {
            if (!empty($full['dateModified'])) {
                $schemas[count($schemas) - 1]['dateModified'] = $full['dateModified'];
            }
            if (!empty($full['image'])) {
                $schemas[count($schemas) - 1]['image'] = $baseUrl . $full['image'];
            }
            // Conteúdo editorial nosso (repo); remove só atributos de estilo/classe.
            $content = preg_replace('/\s(class|style)="[^"]*"/', '', (string) $full['contentHtml']);
            $content = preg_replace('#<(script|style|iframe)\b[^>]*>.*?</\1>#is', '', $content);
            $bodyHtml = '<p>' . $esc($full['subtitle'] ?? $g['desc']) . '</p>' . $content;
            if (!empty($full['faqs'])) {
                $bodyHtml .= '<h2>Perguntas frequentes</h2>';
                $faqEntities = [];
                foreach ($full['faqs'] as $faq) {
                    $bodyHtml .= '<h3>' . $esc($faq['question']) . '</h3><p>' . $esc($faq['answer']) . '</p>';
                    $faqEntities[] = [
                        '@type' => 'Question',
                        'name' => $faq['question'],
                        'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq['answer']],
                    ];
                }
                $schemas[] = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $faqEntities];
            }
            $links = [];
            foreach ($full['relatedProducts'] ?? [] as $rp) {
                $links[] = '<li><a href="/produto/' . $esc($rp['slug']) . '">' . $esc($rp['name']) . '</a></li>';
            }
            foreach ($full['relatedCategories'] ?? [] as $rc) {
                $links[] = '<li><a href="/categoria/' . $esc($rc['slug']) . '">' . $esc($rc['name']) . '</a></li>';
            }
            if ($links) {
                $bodyHtml .= '<h2>Produtos e categorias citados</h2><ul>' . implode('', $links) . '</ul>';
            }
        }
        $schemas[] = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'Início', 'item' => $baseUrl . '/'],
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'Guia da Manicure', 'item' => $baseUrl . '/guia'],
                ['@type' => 'ListItem', 'position' => 3, 'name' => $full['title'] ?? $g['title'], 'item' => $canonicalUrl],
            ],
        ];
        $semanticBody = '<article style="max-width:860px;margin:30px auto;padding:24px;font-family:sans-serif;color:#18181b;line-height:1.6;">'
            . '<nav aria-label="Navegação Estrutural"><a href="/">Início</a> &gt; <a href="/guia">Guia da Manicure</a></nav>'
            . '<h1>' . $esc($full['title'] ?? $g['title']) . '</h1>'
            . $bodyHtml
            . '</article>';
    } else {
        $httpStatus = 404;
        $robotsDirective = 'noindex, nofollow';
        $seoTitle = 'Guia não encontrado | Mistura Feminina';
        $seoDescription = 'O guia solicitado não foi encontrado.';
    }
}
// Rotas estáticas públicas conhecidas
elseif (isset($staticMeta[$path])) {
    $seoTitle = $staticMeta[$path]['title'];
    $seoDescription = $staticMeta[$path]['desc'];
    if ($hasFilterParams) {
        $robotsDirective = 'noindex, follow';
    }
    if ($path === '/' && !$hasFilterParams) {
        // Home: vitrine estática com categorias e produtos ativos (links internos reais para rastreadores).
        $homeData = mf_cache_get_or_set('home_links_v1', function () {
            $pdo = mf_get_pdo();
            if (!$pdo) return '__DB_UNAVAILABLE__';
            try {
                $cats = $pdo->query('
                    SELECT DISTINCT c.name, c.slug
                    FROM categories c
                    JOIN category_product cp ON cp.category_id = c.id
                    JOIN products p ON p.id = cp.product_id
                    WHERE c.is_active = 1 AND p.is_active = 1 AND p.deleted_at IS NULL
                    ORDER BY c.name ASC
                    LIMIT 60
                ');
                $prods = $pdo->query('
                    SELECT p.name, p.slug
                    FROM products p
                    WHERE p.is_active = 1 AND p.deleted_at IS NULL AND p.is_test = 0
                    ORDER BY p.updated_at DESC
                    LIMIT 60
                ');
                return [
                    'cats' => $cats ? $cats->fetchAll() : [],
                    'prods' => $prods ? $prods->fetchAll() : [],
                ];
            } catch (Throwable) {
                return '__DB_UNAVAILABLE__';
            }
        });
        if (is_array($homeData)) {
            $catLis = [];
            foreach ($homeData['cats'] ?? [] as $hc) {
                $catLis[] = '<li><a href="/categoria/' . htmlspecialchars($hc['slug'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars(mf_clean_str($hc['name']), ENT_QUOTES, 'UTF-8') . '</a></li>';
            }
            $prodLis = [];
            foreach ($homeData['prods'] ?? [] as $hp) {
                $prodLis[] = '<li><a href="/produto/' . htmlspecialchars($hp['slug'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars(mf_clean_str($hp['name']), ENT_QUOTES, 'UTF-8') . '</a></li>';
            }
            $semanticBody = '<article style="max-width:860px;margin:30px auto;padding:24px;font-family:sans-serif;color:#18181b;line-height:1.6;">'
                . '<h1>Mistura Feminina Cosméticos</h1>'
                . '<p>' . htmlspecialchars($seoDescription, ENT_QUOTES, 'UTF-8') . '</p>'
                . '<nav aria-label="Seções"><a href="/categorias">Todas as categorias</a> · <a href="/marcas">Marcas</a> · <a href="/promocoes">Promoções</a> · <a href="/novidades">Novidades</a> · <a href="/guia">Guia de unhas</a></nav>'
                . (empty($catLis) ? '' : '<h2>Categorias</h2><ul>' . implode('', $catLis) . '</ul>')
                . (empty($prodLis) ? '' : '<h2>Produtos</h2><ul>' . implode('', $prodLis) . '</ul>')
                . '</article>';
        }
    }
    if ($path !== '/') {
        $extraLinks = '';
        if ($path === '/guia') {
            $lis = [];
            foreach ($nailGuides as $gSlug => $gInfo) {
                $lis[] = '<li><a href="/guia/' . htmlspecialchars($gSlug, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($gInfo['title'], ENT_QUOTES, 'UTF-8') . '</a></li>';
            }
            $extraLinks = '<ul>' . implode('', $lis) . '</ul>';
        } elseif ($path === '/categorias') {
            $activeCats = mf_cache_get_or_set('dir_cats_v1', function () {
                $pdo = mf_get_pdo();
                if (!$pdo) return '__DB_UNAVAILABLE__';
                try {
                    $stmt = $pdo->query('
                        SELECT DISTINCT c.name, c.slug
                        FROM categories c
                        JOIN category_product cp ON cp.category_id = c.id
                        JOIN products p ON p.id = cp.product_id
                        WHERE c.is_active = 1 AND p.is_active = 1 AND p.deleted_at IS NULL
                        ORDER BY c.name ASC
                        LIMIT 60
                    ');
                    return $stmt ? $stmt->fetchAll() : [];
                } catch (Throwable) {
                    return '__DB_UNAVAILABLE__';
                }
            });
            if (is_array($activeCats) && !empty($activeCats)) {
                $lis = [];
                foreach ($activeCats as $ac) {
                    $lis[] = '<li><a href="/categoria/' . htmlspecialchars($ac['slug'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars(mf_clean_str($ac['name']), ENT_QUOTES, 'UTF-8') . '</a></li>';
                }
                $extraLinks = '<ul>' . implode('', $lis) . '</ul>';
            }
        } elseif ($path === '/marcas') {
            $activeBrands = mf_cache_get_or_set('dir_brands_v1', function () {
                $pdo = mf_get_pdo();
                if (!$pdo) return '__DB_UNAVAILABLE__';
                try {
                    $stmt = $pdo->query('
                        SELECT DISTINCT b.name, b.slug
                        FROM brands b
                        JOIN products p ON p.brand_id = b.id
                        WHERE b.is_active = 1 AND p.is_active = 1 AND p.deleted_at IS NULL
                        ORDER BY b.name ASC
                        LIMIT 40
                    ');
                    return $stmt ? $stmt->fetchAll() : [];
                } catch (Throwable) {
                    return '__DB_UNAVAILABLE__';
                }
            });
            if (is_array($activeBrands) && !empty($activeBrands)) {
                $lis = [];
                foreach ($activeBrands as $ab) {
                    $lis[] = '<li><a href="/marca/' . htmlspecialchars($ab['slug'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars(mf_clean_str($ab['name']), ENT_QUOTES, 'UTF-8') . '</a></li>';
                }
                $extraLinks = '<ul>' . implode('', $lis) . '</ul>';
            }
        }
        $semanticBody = '<article style="max-width:860px;margin:30px auto;padding:24px;font-family:sans-serif;color:#18181b;line-height:1.6;">'
            . '<nav aria-label="Navegação Estrutural"><a href="/">Início</a> &gt; <span>' . htmlspecialchars($seoTitle, ENT_QUOTES, 'UTF-8') . '</span></nav>'
            . '<h1>' . htmlspecialchars(explode('|', $seoTitle)[0], ENT_QUOTES, 'UTF-8') . '</h1>'
            . '<p>' . htmlspecialchars($seoDescription, ENT_QUOTES, 'UTF-8') . '</p>'
            . $extraLinks
            . '</article>';
    }
}
// Páginas institucionais CMS dinâmicas: /{slug}
elseif (preg_match('#^/([a-zA-Z0-9_\-]+)$#', $path, $matches)) {
    $pageSlug = strtolower($matches[1]);
    $pageData = mf_cache_get_or_set('cms_v3_' . $pageSlug, function () use ($pageSlug) {
        $pdo = mf_get_pdo();
        if (!$pdo) return '__DB_UNAVAILABLE__';
        try {
            $stmt = $pdo->prepare('SELECT slug, title, content_html, seo_title, seo_description FROM content_pages WHERE slug = ? AND is_published = 1 LIMIT 1');
            $stmt->execute([$pageSlug]);
            return $stmt->fetch() ?: null;
        } catch (Throwable) {
            return '__DB_UNAVAILABLE__';
        }
    });

    if ($pageData === null) {
        $httpStatus = 404;
        $robotsDirective = 'noindex, nofollow';
        $seoTitle = 'Página não encontrada | Mistura Feminina';
        $seoDescription = 'O endereço solicitado não está disponível na Mistura Feminina Cosméticos.';
    } elseif (is_array($pageData)) {
        $pTitle = mf_clean_str($pageData['title']);
        $seoTitle = !empty($pageData['seo_title'])
            ? mf_clean_str($pageData['seo_title'])
            : "{$pTitle} | Mistura Feminina Cosméticos";
        $seoDescription = !empty($pageData['seo_description'])
            ? mf_clean_str($pageData['seo_description'])
            : "Informações sobre {$pTitle} na Mistura Feminina Cosméticos.";
        $semanticBody = '<article style="max-width:860px;margin:30px auto;padding:24px;font-family:sans-serif;color:#18181b;line-height:1.6;">'
            . '<nav aria-label="Navegação Estrutural"><a href="/">Início</a> &gt; <span>' . htmlspecialchars($pTitle, ENT_QUOTES, 'UTF-8') . '</span></nav>'
            . '<h1>' . htmlspecialchars($pTitle, ENT_QUOTES, 'UTF-8') . '</h1>'
            . '<p>' . htmlspecialchars($seoDescription, ENT_QUOTES, 'UTF-8') . '</p>'
            . preg_replace('#</?noscript\b[^>]*>#i', '', (string) ($pageData['content_html'] ?? ''))
            . '</article>';
    }
}
// Qualquer outra rota não reconhecida: HTTP 404 real + noindex
else {
    $httpStatus = 404;
    $robotsDirective = 'noindex, nofollow';
    $seoTitle = 'Página não encontrada | Mistura Feminina';
    $seoDescription = 'O endereço solicitado não está disponível na Mistura Feminina Cosméticos.';
}

// 5. Injeção de Tags no HTML (marcadas com data-ssr-seo="true" para deduplicação limpa na hidratação SPA)
$output = $rawHtml;

// 1. Substitui <title> (preg_replace_callback evita interpretacao de $ em precos como backreference)
$titleTag = '<title data-ssr-seo="true">' . htmlspecialchars($seoTitle, ENT_QUOTES, 'UTF-8') . '</title>';
$output = preg_replace_callback(
    '/<title\b[^>]*>.*?<\/title>/is',
    static fn (): string => $titleTag,
    $output,
    1
) ?? $output;

// 2. Substitui meta description
$metaDescTag = '<meta data-ssr-seo="true" name="description" content="' . htmlspecialchars($seoDescription, ENT_QUOTES, 'UTF-8') . '" />';
if (preg_match('/<meta\b[^>]*name=["\']description["\'][^>]*>/i', $output)) {
    $output = preg_replace_callback('/<meta\b[^>]*name=["\']description["\'][^>]*>/i', static fn (): string => $metaDescTag, $output, 1) ?? $output;
} else {
    $output = str_replace('</head>', "  {$metaDescTag}\n</head>", $output);
}

// 3. Substitui ou injeta meta robots alinhada ao X-Robots-Tag
$metaRobotsTag = '<meta data-ssr-seo="true" name="robots" content="' . htmlspecialchars($robotsDirective, ENT_QUOTES, 'UTF-8') . '" />';
if (preg_match('/<meta\b[^>]*name=["\']robots["\'][^>]*>/i', $output)) {
    $output = preg_replace_callback('/<meta\b[^>]*name=["\']robots["\'][^>]*>/i', static fn (): string => $metaRobotsTag, $output, 1) ?? $output;
} else {
    $output = str_replace('</head>', "  {$metaRobotsTag}\n</head>", $output);
}

// 4. Substitui link canonical (omitido em 404; estrito nas demais rotas)
if ($httpStatus === 404) {
    $output = preg_replace('/<link\b[^>]*rel=["\']canonical["\'][^>]*>\s*/i', '', $output) ?? $output;
} else {
    $canonicalTag = '<link data-ssr-seo="true" rel="canonical" href="' . htmlspecialchars($canonicalUrl, ENT_QUOTES, 'UTF-8') . '" />';
    if (preg_match('/<link\b[^>]*rel=["\']canonical["\'][^>]*>/i', $output)) {
        $output = preg_replace_callback('/<link\b[^>]*rel=["\']canonical["\'][^>]*>/i', static fn (): string => $canonicalTag, $output, 1) ?? $output;
    } else {
        $output = str_replace('</head>', "  {$canonicalTag}\n</head>", $output);
    }
}

// 5. OpenGraph & Twitter
$ogTags = [
    'og:title' => $seoTitle,
    'og:description' => $seoDescription,
    'og:url' => $canonicalUrl,
    'og:type' => $seoType,
    'og:image' => $seoImage,
    'twitter:title' => $seoTitle,
    'twitter:description' => $seoDescription,
    'twitter:image' => $seoImage,
];
if ($isProduct && $productPrice !== null) {
    $ogTags['product:price:amount'] = $productPrice;
    $ogTags['product:price:currency'] = 'BRL';
}

foreach ($ogTags as $prop => $val) {
    $isOg = str_starts_with($prop, 'og:') || str_starts_with($prop, 'product:');
    $attr = $isOg ? 'property' : 'name';
    $newTag = '<meta data-ssr-seo="true" ' . $attr . '="' . htmlspecialchars($prop, ENT_QUOTES, 'UTF-8') . '" content="' . htmlspecialchars($val, ENT_QUOTES, 'UTF-8') . '" />';
    $pattern = '/<meta\b[^>]*' . $attr . '=["\']' . preg_quote($prop, '/') . '["\'][^>]*>/i';
    if (preg_match($pattern, $output)) {
        $output = preg_replace_callback($pattern, static fn (): string => $newTag, $output, 1) ?? $output;
    } else {
        $output = str_replace('</head>', "  {$newTag}\n</head>", $output);
    }
}

// 6. Injeta Schema.org JSON-LD
if (!empty($schemas)) {
    $jsonLdBlock = '';
    foreach ($schemas as $s) {
        $jsonLdBlock .= "\n    <script data-ssr-seo=\"true\" type=\"application/ld+json\">\n" . json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n    </script>";
    }
    $output = str_replace('</head>', "{$jsonLdBlock}\n</head>", $output);
}

// 7. Injeta conteúdo semântico só no <noscript data-ssr-body> (preserva os noscript do GTM/Pixel;
//    callback evita backreference com $ em preços)
if (!empty($semanticBody)) {
    $ssrBodyPattern = '/<noscript data-ssr-body>.*?<\/noscript>/is';
    if (preg_match($ssrBodyPattern, $output)) {
        $output = preg_replace_callback($ssrBodyPattern, static fn (): string => "<noscript data-ssr-body>{$semanticBody}</noscript>", $output, 1) ?? $output;
    } else {
        $output = str_replace('</body>', "<noscript data-ssr-body>{$semanticBody}</noscript>\n</body>", $output);
    }
}

// Entrega código HTTP e cabeçalhos SEO estritos
http_response_code($httpStatus);
header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: ' . $robotsDirective);
header('X-SEO-Gateway: MisturaFeminina-Prerender/2.0');

echo $output;
exit;
