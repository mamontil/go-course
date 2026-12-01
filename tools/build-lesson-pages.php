<?php
/**
 * Сборка страниц уроков для go.zanyatsya.ru
 *
 * Делает две вещи:
 *   1. frontend/lesson/{id}-{slug}/index.html — копия приложения с уникальными title, description и canonical
 *   2. frontend/sitemap.xml — карта сайта с красивыми адресами
 *
 * Запуск: php tools/build-lesson-pages.php
 */

$root = dirname(__DIR__);
$dataDir = $root . '/frontend/js/data';
$templatePath = $root . '/frontend/index.html';

/**
 * Транслит для адресов
 */
function lesson_slug(string $text): string
{
    $map = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
        'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'j', 'к' => 'k', 'л' => 'l', 'м' => 'm',
        'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
        'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '',
        'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
    ];
    $text = mb_strtolower(trim($text), 'UTF-8');
    $text = strtr($text, $map);
    $text = preg_replace('~[^a-z0-9]+~u', '-', $text);
    $text = trim($text, '-');

    return $text === '' ? 'urok' : substr($text, 0, 80);
}

/**
 * Читаем уроки из файлов js/data/module*.js
 */
function load_lessons(string $dataDir): array
{
    $lessons = [];
    foreach (glob($dataDir . '/module*.js') as $file) {
        $source = (string)file_get_contents($file);
        // Каждый урок начинается с блока, где есть id, moduleTitle и title
        if (!preg_match_all('~\bid:\s*(\d+),\s*\n\s*moduleId:\s*(\d+),\s*\n\s*moduleTitle:\s*"([^"]*)",\s*\n\s*title:\s*"([^"]*)"~u', $source, $m, PREG_SET_ORDER)) {
            fwrite(STDERR, "Не удалось разобрать $file\n");
            continue;
        }
        foreach ($m as $row) {
            // Первый абзац теории — для description
            $pos = strpos($source, 'id: ' . $row[1] . ',');
            $theory = '';
            if ($pos !== false && preg_match('~theory:\s*`(.*?)`~s', substr($source, $pos, 4000), $t)) {
                $theory = $t[1];
            }
            $plain = trim(preg_replace('~\s+~u', ' ', strip_tags(str_replace('<', ' <', $theory))));
            $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $plain = str_replace(['*', '#', '`'], '', $plain);
            // В начале обычно повторяется название урока — убираем дубль
            $plain = trim(preg_replace('~^' . preg_quote($row[4], '~') . '\s*~u', '', $plain));
            $plain = trim(preg_replace('~\s+~u', ' ', $plain));

            $lessons[] = [
                'id' => (int)$row[1],
                'module_id' => (int)$row[2],
                'module_title' => $row[3],
                'title' => $row[4],
                'description' => $plain,
            ];
        }
    }
    usort($lessons, fn($a, $b) => $a['id'] <=> $b['id']);

    return $lessons;
}

/**
 * Заголовок урока без префикса «Урок N:»
 */
function lesson_short_title(string $title): string
{
    return trim(preg_replace('~^Урок\s+\d+:\s*~u', '', $title));
}

$lessons = load_lessons($dataDir);
if (!$lessons) {
    fwrite(STDERR, "Уроки не найдены\n");
    exit(1);
}

$template = (string)file_get_contents($templatePath);
if (strpos($template, 'style.css') !== false && strpos($template, 'href="/style.css"') === false) {
    fwrite(STDERR, "В шаблоне относительный путь к style.css — страницы уроков будут без стилей\n");
}

$site = 'https://go.zanyatsya.ru';
$written = 0;

foreach ($lessons as $lesson) {
    $short = lesson_short_title($lesson['title']);
    $slug = lesson_slug($short);
    $path = '/lesson/' . $lesson['id'] . '-' . $slug;
    $url = $site . $path;

    $title = $short . ' — урок ' . $lesson['id'] . ' курса Go с тренажёром';
    $description = $lesson['description'] !== ''
        ? mb_substr($lesson['description'], 0, 180)
        : $short . ': разбор темы и практика в интерактивном тренажёре Go.';

    $html = $template;
    $html = preg_replace('~<title>.*?</title>~su', '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>', $html, 1);
    $html = preg_replace('~<meta name="description" content="[^"]*">~u', '<meta name="description" content="' . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '">', $html, 1);
    $html = preg_replace('~<link rel="canonical" id="canonical-link" href="[^"]*">~u', '<link rel="canonical" id="canonical-link" href="' . $url . '">', $html, 1);
    $html = preg_replace('~<meta property="og:title" content="[^"]*">~u', '<meta property="og:title" content="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '">', $html, 1);
    $html = preg_replace('~<meta property="og:description" content="[^"]*">~u', '<meta property="og:description" content="' . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '">', $html, 1);
    $html = preg_replace('~<meta property="og:url" content="[^"]*">~u', '<meta property="og:url" content="' . $url . '">', $html, 1);
    $html = preg_replace('~<meta name="twitter:title" content="[^"]*">~u', '<meta name="twitter:title" content="' . htmlspecialchars($short, ENT_QUOTES, 'UTF-8') . '">', $html, 1);
    $html = preg_replace('~<meta name="twitter:description" content="[^"]*">~u', '<meta name="twitter:description" content="' . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '">', $html, 1);

    // Передаём номер урока приложению до загрузки модуля с данными
    $inject = '<script>window.__LESSON_ID__ = ' . $lesson['id'] . ';</script>' . "\n" . '<script type="module" src="/js/lessons.js"></script>';
    $html = str_replace('<script type="module" src="/js/lessons.js"></script>', $inject, $html);

    $dir = $root . '/frontend/lesson/' . $lesson['id'] . '-' . $slug;
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        fwrite(STDERR, "Не удалось создать $dir\n");
        continue;
    }
    file_put_contents($dir . '/index.html', $html);
    $written++;
    $lessons[array_search($lesson, $lessons, true)]['slug'] = $slug;
}

// Карта сайта
$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
$xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
$xml .= "  <url><loc>{$site}/</loc><changefreq>weekly</changefreq><priority>1.0</priority></url>\n";
$xml .= "  <url><loc>{$site}/quiz.html</loc><changefreq>monthly</changefreq><priority>0.6</priority></url>\n";
foreach ($lessons as $lesson) {
    $slug = $lesson['slug'] ?? lesson_slug(lesson_short_title($lesson['title']));
    $xml .= '  <url><loc>' . $site . '/lesson/' . $lesson['id'] . '-' . $slug . '</loc>'
        . '<changefreq>monthly</changefreq><priority>0.8</priority></url>' . "\n";
}
$xml .= '</urlset>' . "\n";
file_put_contents($root . '/frontend/sitemap.xml', $xml);

echo "Страниц уроков: $written, уроков в карте сайта: " . count($lessons) . "\n";
