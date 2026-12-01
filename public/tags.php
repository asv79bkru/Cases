<?php

declare(strict_types=1);

/**
 * Веб-интерфейс разметки кейсов (:8081, рядом с upload.php) — здесь теги и метки «не кейс»
 * живут в базе (catalog.sqlite), а не в заметках докладчика Google Slides/pptx. Файл исходника
 * после этого не содержит служебных пометок вообще.
 *
 * Разметка — списком: каждая карточка — слайд; слева содержимое слайда (превью, заголовок,
 * текст, комментарии рецензентов — служебные пометки, в презентацию клиенту не попадают),
 * справа — утверждённые теги, предложенные (словарь/LLM,
 * принять/отклонить) и добавление новых тегов с автодополнением по справочнику. Инверсная
 * метка: по умолчанию слайд — кейс; эксперт отмечает только «не кейс» (обложка, о компании,
 * контакты). Вкладка «Теги» — правка справочника: переименование/слияние дублей вида
 * «авто»/«автопром», счётчики покрытия кейсов.
 *
 * Фильтры над карточками включают поиск по тегам свободным текстом с логикой «И»/«ИЛИ» —
 * тем же алгоритмом, что и запрос «кейсы» в чате (CasesBot\Query\QueryParser); фильтрация
 * идёт по id найденных на сервере кейсов.
 *
 * У каждого слайда есть чекбокс «выбрать»: слайды «не кейс» (обложка, о компании, контакты)
 * отмечены по умолчанию, эксперт отмечает кейсы. Счётчик вверху показывает число выбранных
 * кейсов (слайды с пометкой «не кейс» в него не попадают). Отмеченное (хранение — localStorage,
 * переживает перезагрузку страницы) собирается кнопкой «Создать презентацию из выбранных
 * слайдов» в pptx-подборку (CaseDeckBuilder, файл
 * в storage/output, раздача экшеном ?action=download). Выбор сбрасывается ссылкой в панели
 * фильтров — к дефолту («не кейсы» отмечены, кейсы сняты).
 *
 * Изменения сохраняются сразу по действию (fetch, POST + JSON). Доступ защищён тем же
 * HTTP Basic Auth, что и загрузчик (UPLOAD_USERNAME/UPLOAD_PASSWORD в .env) — без обоих
 * значений страница отказывает в доступе.
 */

require __DIR__ . '/../vendor/autoload.php';

use CasesBot\Catalog\CatalogRepository;
use CasesBot\Catalog\TagTaxonomy;
use CasesBot\Presentation\CaseDeckBuilder;
use CasesBot\Presentation\SlideCloner;
use CasesBot\Query\QueryParser;
use CasesBot\Storage\LocalPresentationsClient;

$envPath = __DIR__ . '/../.env';
if (is_file($envPath)) {
    foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        if (getenv($key) === false) {
            putenv($key . '=' . trim($value));
        }
    }
}

$config = require __DIR__ . '/../config/config.php';

function requireAuth(array $config): void
{
    $username = $config['upload']['username'];
    $password = $config['upload']['password'];

    if ($username === '' || $password === '') {
        http_response_code(500);
        echo 'Веб-интерфейс разметки не настроен: задайте UPLOAD_USERNAME и UPLOAD_PASSWORD в .env.';
        exit;
    }

    $givenUser = $_SERVER['PHP_AUTH_USER'] ?? '';
    $givenPass = $_SERVER['PHP_AUTH_PW'] ?? '';

    if (!hash_equals($username, $givenUser) || !hash_equals($password, $givenPass)) {
        header('WWW-Authenticate: Basic realm="CasesBot"');
        http_response_code(401);
        echo 'Требуется авторизация.';
        exit;
    }
}

requireAuth($config);

$catalog = new CatalogRepository(
    $config['catalog']['storage_path'],
    __DIR__ . '/../storage/catalog/schema.sql',
    $config['catalog']['images_path']
);
$taxonomy = new TagTaxonomy($config['tags_taxonomy_path'], $config['tag_relations_path'] ?? null, $config['tag_display_path'] ?? null);
$queryParser = new QueryParser($taxonomy, $catalog);

/** JSON-ответ и завершение (все POST-действия интерфейса). */
function jsonOut(array $data): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Состояние карточки слайда после мутации — ровно то, что перерисовывает JS. */
function cardState(CatalogRepository $catalog, int $caseId): array
{
    $case = $catalog->caseById($caseId);
    if ($case === null) {
        return ['ok' => false, 'error' => "Кейс #{$caseId} не найден (слайд удалён из исходника?)"];
    }

    return [
        'ok' => true,
        'case' => [
            'id' => (int) $case['id'],
            'slide_number' => (int) $case['slide_number'],
            'tags' => $case['tags'] !== null ? array_map('trim', explode(', ', $case['tags'])) : [],
            'reviewed' => (int) $case['tags_reviewed'] === 1,
            'is_not_case' => (int) $case['is_not_case'] === 1,
            'suggestions' => $catalog->pendingSuggestionsForCase($caseId),
        ],
    ];
}

/** Поиск по тегам «как в чате» — распознавание и логика И/ИЛИ целиком в QueryParser. */
function tagSearchState(QueryParser $queryParser, string $query): array
{
    $result = $queryParser->matchCaseIds($query);

    $message = '';
    if ($result['tags'] === []) {
        $message = 'Не нашёл известных тегов в запросе — фильтр не применён, поправьте запрос.';
    } elseif ($result['ids'] === []) {
        $message = 'По этому запросу ничего не нашлось.';
    }

    return ['ok' => true, 'ids' => $result['ids'], 'tags' => $result['tags'], 'message' => $message];
}

// Превью слайда: картинки лежат в storage/catalog/images/ — каталог не отдан по HTTP,
// файл отдаём этим экшеном (basename-фильтр — только имя, без обхода путей).
if (($_GET['action'] ?? '') === 'image') {
    $imagesDir = rtrim((string) $config['catalog']['images_path'], '/\\');
    $file = basename((string) ($_GET['file'] ?? ''));
    $path = $imagesDir . '/' . $file;

    if ($file === '' || !is_file($path)) {
        http_response_code(404);
        exit;
    }

    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif'][$ext] ?? 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Cache-Control: private, max-age=3600');
    readfile($path);
    exit;
}

// Готовая подборка из выбранных слайдов (build_deck — файл в storage/output, само имя
// сгенерировано на сервере; basename-фильтр — как в экшене image, без обхода путей).
if (($_GET['action'] ?? '') === 'download') {
    $outputDir = rtrim((string) $config['storage']['output'], '/\\');
    $file = basename((string) ($_GET['file'] ?? ''));
    $path = $outputDir . '/' . $file;

    if ($file === '' || !is_file($path) || !str_ends_with(mb_strtolower($file), '.pptx')) {
        http_response_code(404);
        exit;
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.presentationml.presentation');
    // filename* — имя с кириллицей по RFC 5987 (в storage/output имена собираются из имени исходника).
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($file));
    readfile($path);
    exit;
}

// ---------------------------------------------------------------- POST-действия
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $caseId = (int) ($_POST['case_id'] ?? 0);

    switch ($action) {
        case 'save_tags':
            $tags = json_decode((string) ($_POST['tags'] ?? '[]'), true);
            if (!is_array($tags)) {
                jsonOut(['ok' => false, 'error' => 'Некорректный список тегов.']);
            }

            // Нормализация: «1с erp» -> «erp», регистр/пробелы — к канонической форме справочника.
            $tags = $taxonomy->normalizeTags(array_map('strval', $tags));

            $catalog->setCaseTags($caseId, $tags);

            // Предложения, совпавшие с сохранённым набором, — приняты, очередь по кейсу чистится.
            foreach ($catalog->pendingSuggestionsForCase($caseId) as $suggestion) {
                if (in_array(mb_strtolower($suggestion['tag']), array_map('mb_strtolower', $tags), true)) {
                    $catalog->resolveSuggestion($suggestion['id'], true);
                }
            }

            jsonOut(cardState($catalog, $caseId));

        case 'accept_suggestion':
            $catalog->resolveSuggestion((int) ($_POST['suggestion_id'] ?? 0), true);
            jsonOut(cardState($catalog, $caseId));

        case 'reject_suggestion':
            $catalog->resolveSuggestion((int) ($_POST['suggestion_id'] ?? 0), false);
            jsonOut(cardState($catalog, $caseId));

        case 'accept_all_suggestions':
            $catalog->acceptAllSuggestions($caseId);
            jsonOut(cardState($catalog, $caseId));

        case 'set_not_case':
            $catalog->setNotCase($caseId, ($_POST['value'] ?? '0') === '1');
            jsonOut(cardState($catalog, $caseId));

        case 'tag_search':
            jsonOut(tagSearchState($queryParser, trim((string) ($_POST['query'] ?? ''))));

        case 'build_deck':
            $sourceFileId = (string) ($_POST['file'] ?? '');
            $ids = json_decode((string) ($_POST['cases'] ?? '[]'), true);
            if (!is_array($ids) || $ids === []) {
                jsonOut(['ok' => false, 'error' => 'Не выбран ни один слайд.']);
            }

            // В подборку попадают только отмеченные галкой слайды этой презентации:
            // чужие или уже удалённые из каталога id молча пропускаем.
            $wanted = array_map('intval', $ids);
            $slideNumbers = [];
            foreach ($catalog->casesForFile($sourceFileId) as $case) {
                if (in_array((int) $case['id'], $wanted, true)) {
                    $slideNumbers[] = (int) $case['slide_number'];
                }
            }

            if ($slideNumbers === []) {
                jsonOut(['ok' => false, 'error' => 'Среди отмеченных нет слайдов этой презентации.']);
            }

            try {
                $deckPath = (new CaseDeckBuilder(
                    new SlideCloner($config['python']['bin'], $config['python']['slide_cloner']),
                    new LocalPresentationsClient($config['presentations']['folder_path']),
                    $config['storage']['output']
                ))->build($sourceFileId, $slideNumbers);
            } catch (\Throwable $e) {
                jsonOut(['ok' => false, 'error' => 'Не удалось собрать презентацию: ' . $e->getMessage()]);
            }

            jsonOut([
                'ok' => true,
                'slides' => count($slideNumbers),
                'file' => basename($deckPath),
                'download' => '?action=download&file=' . rawurlencode(basename($deckPath)),
            ]);

        case 'rename_tag':
            $tagId = (int) ($_POST['tag_id'] ?? 0);
            $newName = trim((string) ($_POST['name'] ?? ''));
            // Каноническая форма, если новое имя — известный тег/синоним.
            $newName = $taxonomy->normalize($newName) ?? $newName;

            try {
                $outcome = $catalog->renameTag($tagId, $newName);
            } catch (\InvalidArgumentException $e) {
                jsonOut(['ok' => false, 'error' => $e->getMessage()]);
            }

            jsonOut(['ok' => true, 'outcome' => $outcome, 'tags' => $catalog->allTagsWithCounts()]);

        case 'delete_tag':
            $catalog->deleteTag((int) ($_POST['tag_id'] ?? 0));
            jsonOut(['ok' => true, 'tags' => $catalog->allTagsWithCounts()]);

        default:
            jsonOut(['ok' => false, 'error' => 'Неизвестное действие.']);
    }
}

// ---------------------------------------------------------------- GET: страница
$presentations = $catalog->presentationsInCatalog();

$currentFile = (string) ($_GET['file'] ?? '');
if ($currentFile === '' || !in_array($currentFile, array_column($presentations, 'source_file_id'), true)) {
    $currentFile = $presentations[0]['source_file_id'] ?? '';
}

$cases = $currentFile !== '' ? $catalog->casesForFile($currentFile) : [];
$pendingByCase = $catalog->pendingSuggestionsForCases(array_map(
    static fn (array $case): int => (int) $case['id'],
    $cases
));

// Список для автодополнения и поиска по тегам: только теги, реально привязанные к видимым
// кейсам (CatalogRepository::allTags) — по каждому тегу из списка находится хотя бы один слайд.
// Осиротевшие теги (строка есть, привязанных кейсов нет — после правок разметки) в список не
// попадают: по ним искать нечего, управляются на вкладке «Справочник тегов». displayTags
// сводит аналоги (синонимы и регистровые варианты) к одному тегу.
$knownTags = $taxonomy->displayTags($catalog->allTags());

$imageByCase = [];
foreach ($cases as $case) {
    $images = $catalog->imagesForCase((int) $case['id']);
    if ($images !== []) {
        $imageByCase[(int) $case['id']] = basename($images[0]);
    }
}

?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Разметка кейсов — CasesBot</title>
<link rel="stylesheet" href="/assets/style.css">
</head>
<body>

<h1>Разметка кейсов</h1>
<div class="nav">
  <a href="?tab=cases<?= $currentFile !== '' ? '&file=' . urlencode($currentFile) : '' ?>" class="<?= ($_GET['tab'] ?? 'cases') !== 'tags' ? 'active' : '' ?>">Разметка</a>
  <a href="?tab=tags" class="<?= ($_GET['tab'] ?? 'cases') === 'tags' ? 'active' : '' ?>">Справочник тегов</a>
  <a href="/upload.php" target="_blank">Загрузка презентаций</a>
</div>

<?php if (($_GET['tab'] ?? 'cases') === 'tags'): ?>

<h2>Справочник тегов</h2>
<p class="muted">
  Частоты показывают покрытие: тег с одним-двумя кейсами — кандидат в синонимы соседнего
  (слейте их переименованием в существующее имя). Переименование в имя существующего тега
  выполняет слияние: все кейсы переезжают на целевой тег.
</p>
<table id="tag-table">
  <tr><th>Тег</th><th>Кейсов</th><th>Действия</th></tr>
  <?php foreach ($catalog->allTagsWithCounts() as $tag): ?>
  <tr data-tag-id="<?= (int) $tag['id'] ?>">
    <td class="tag-name"><?= htmlspecialchars((string) $tag['name'], ENT_QUOTES) ?></td>
    <td class="tag-count"><?= (int) $tag['case_count'] ?></td>
    <td>
      <span class="inline">
        <input type="text" class="rename-input" placeholder="новое имя или имя существующего">
        <button onclick="renameTag(this)">Переименовать/слить</button>
        <button onclick="deleteTag(this)">Удалить</button>
      </span>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
<p class="muted" id="tag-message"></p>

<script>
function tagApi(action, data) {
  const form = new FormData();
  form.append('action', action);
  for (const [key, value] of Object.entries(data)) {
    form.append(key, value);
  }
  return fetch('', { method: 'POST', body: form }).then((response) => response.json());
}

function renameTag(button) {
  const row = button.closest('tr');
  const name = row.querySelector('.rename-input').value.trim();
  if (!name) {
    document.getElementById('tag-message').textContent = 'Введите новое имя тега.';
    return;
  }
  tagApi('rename_tag', { tag_id: row.dataset.tagId, name })
    .then((result) => {
      if (!result.ok) {
        document.getElementById('tag-message').textContent = result.error;
        return;
      }
      document.getElementById('tag-message').textContent = result.outcome === 'merged'
        ? 'Тег с таким именем уже существовал — кейсы переехали на него (слияние).'
        : 'Тег переименован.';
      setTimeout(() => location.reload(), 800);
    });
}

function deleteTag(button) {
  const row = button.closest('tr');
  if (!confirm('Удалить тег? Кейсы потеряют эту пометку.')) {
    return;
  }
  tagApi('delete_tag', { tag_id: row.dataset.tagId }).then(() => location.reload());
}
</script>

<?php else: ?>

<?php if ($presentations === []): ?>
<p>Каталог пуст — загрузите презентацию и запустите переиндексацию на странице загрузки.</p>
<?php else: ?>

<div class="filters selection-bar">
  <span id="selection-count" class="selection-count">0 кейсов выбрано</span>
  <button id="build-deck" disabled onclick="buildPresentation(this)">Создать презентацию из выбранных слайдов</button>
  <label><input type="checkbox" id="select-all"
         title="Отметить все слайды, видимые в текущей выдаче (по фильтрам и поиску по тегам)"> выбрать все</label>
  <label><input type="checkbox" id="show-selected"> показать выбранные</label>
  <span class="muted" id="deck-status"></span>
  <a href="#" id="reset-selection" title="Вернуть выбор к дефолту: «не кейсы» отмечены, кейсы сняты">сбросить выбор</a>
</div>

<div class="filters">
  <label>Презентация:
    <select onchange="location.href = '?tab=cases&file=' + encodeURIComponent(this.value)">
      <?php foreach ($presentations as $p): ?>
      <option value="<?= htmlspecialchars($p['source_file_id'], ENT_QUOTES) ?>"
        <?= $p['source_file_id'] === $currentFile ? 'selected' : '' ?>>
        <?= htmlspecialchars($p['source_file_name'], ENT_QUOTES) ?>
        (<?= $p['total'] ?> сл., размечено <?= $p['reviewed'] ?><?= $p['pending'] > 0 ? ', предложений ' . $p['pending'] : '' ?>)
      </option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><input type="checkbox" id="hide-reviewed"> скрыть размеченные</label>
  <label><input type="checkbox" id="hide-not-case" checked> скрыть «не кейсы»</label>
  <label for="tag-select-input">Поиск по тегам:</label>
  <span class="tag-select" id="tag-select">
    <span class="tag-select__chips" id="tag-select-chips"></span>
    <input type="text" class="tag-select__input" id="tag-select-input"
           placeholder="выберите или введите тег…"
           title="Начните вводить, чтобы отфильтровать список, либо впишите тег вручную и нажмите Enter. Полный список тегов доступен при каждом открытии.">
    <span class="tag-select__panel" id="tag-select-panel"></span>
  </span>
  <label>сочетание:
    <select id="tag-select-mode" title="Как сочетать выбранные теги">
      <option value="or">любой (ИЛИ)</option>
      <option value="and">все (И)</option>
    </select>
  </label>
  <span class="muted" id="tag-search-count"></span>
</div>

<div id="cards">
<?php foreach ($cases as $case): ?>
  <?php
    $caseId = (int) $case['id'];
    $tags = $case['tags'] !== null ? array_map('trim', explode(', ', $case['tags'])) : [];
    $suggestions = $pendingByCase[$caseId] ?? [];
    $notCase = (int) $case['is_not_case'] === 1;
    $reviewed = (int) $case['tags_reviewed'] === 1;
  ?>
  <div class="card<?= $notCase ? ' not-case' : '' ?>" id="card-<?= $caseId ?>"
       data-id="<?= $caseId ?>"
       data-tags='<?= json_encode($tags, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT) ?>'
       data-suggestions='<?= json_encode($suggestions, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT) ?>'
       data-not-case="<?= $notCase ? '1' : '0' ?>" data-reviewed="<?= $reviewed ? '1' : '0' ?>">
    <div class="card-left">
      <div class="card-title">
        <label class="select-slide-label"
               title="Отметить кейс для презентации из выбранных («не кейсы» отмечены по умолчанию, сброс — ссылкой «сбросить выбор» в фильтрах)">
          <input type="checkbox" class="select-slide" data-id="<?= $caseId ?>" <?= $notCase ? 'checked' : '' ?>> выбрать
        </label>
        Слайд <?= (int) $case['slide_number'] ?>
        <?php if ($reviewed): ?><span class="badge ok">размечено</span>
        <?php elseif ($suggestions !== []): ?><span class="badge warn">есть предложения</span>
        <?php else: ?><span class="badge dim">не размечено</span><?php endif; ?>
        <?php if ($notCase): ?><span class="badge dim">не кейс</span><?php endif; ?>
      </div>
      <div class="card-body-row">
        <div class="card-body-text">
          <?php if (($case['title'] ?? '') !== ''): ?>
          <div class="muted">Заголовок: <?= htmlspecialchars((string) $case['title'], ENT_QUOTES) ?></div>
          <?php endif; ?>
          <div class="slide-text"><?= htmlspecialchars((string) ($case['content'] ?? ''), ENT_QUOTES) ?></div>
          <?php if (($case['reviewer_comments'] ?? '') !== ''): ?>
          <div class="reviewer-comments"><b>Комментарии рецензентов</b> <span class="muted">(служебный комментарий, в презентацию клиенту не попадает):</span>
<?= htmlspecialchars((string) $case['reviewer_comments'], ENT_QUOTES) ?></div>
          <?php endif; ?>
        </div>
        <?php if (isset($imageByCase[$caseId])): ?>
        <img class="preview" src="?action=image&file=<?= urlencode($imageByCase[$caseId]) ?>" alt="превью слайда">
        <?php endif; ?>
      </div>
    </div>
    <div class="card-right">
      <div class="tag-zone">
        <h3>Утверждённые теги</h3>
        <div class="chips approved-chips"></div>
        <h3>Предложенные (словарь / LLM)</h3>
        <div class="chips suggested-chips"></div>
        <div class="add-tag">
          <input type="text" class="new-tag" list="known-tags" placeholder="добавить тег…"
                 onkeydown="if (event.key === 'Enter') addTag(this)">
          <button onclick="addTag(this.previousElementSibling)">+</button>
        </div>
        <div class="row-actions">
          <button onclick="acceptAll(this)">Принять все предложения</button>
          <label><input type="checkbox" class="not-case-toggle" onchange="setNotCase(this)"
            <?= $notCase ? 'checked' : '' ?>> это НЕ кейс</label>
        </div>
        <p class="muted status" style="margin-bottom:0"></p>
      </div>
    </div>
  </div>
<?php endforeach; ?>
</div>

<datalist id="known-tags">
  <?php foreach ($knownTags as $tag): ?>
  <option value="<?= htmlspecialchars($tag, ENT_QUOTES) ?>">
  <?php endforeach; ?>
</datalist>

<script>
const KNOWN_TAGS = <?= json_encode($knownTags, JSON_UNESCAPED_UNICODE) ?>;

function api(action, data) {
  const form = new FormData();
  form.append('action', action);
  for (const [key, value] of Object.entries(data)) {
    form.append(key, value);
  }
  return fetch('', { method: 'POST', body: form })
    .then((response) => response.json());
}

function renderCard(card) {
  const tags = JSON.parse(card.dataset.tags);
  const suggestions = JSON.parse(card.dataset.suggestions);
  const notCase = card.dataset.notCase === '1';

  card.classList.toggle('not-case', notCase);

  const approved = card.querySelector('.approved-chips');
  approved.innerHTML = '';
  for (const tag of tags) {
    const chip = document.createElement('span');
    chip.className = 'chip approved';
    chip.append(tag);
    const remove = document.createElement('button');
    remove.textContent = '×';
    remove.title = 'убрать тег';
    remove.onclick = () => {
      card.dataset.tags = JSON.stringify(tags.filter((t) => t !== tag));
      saveTags(card);
    };
    chip.append(remove);
    approved.append(chip);
  }
  if (tags.length === 0) {
    approved.innerHTML = '<span class="muted">нет</span>';
  }

  const suggested = card.querySelector('.suggested-chips');
  suggested.innerHTML = '';
  for (const s of suggestions) {
    const chip = document.createElement('span');
    chip.className = 'chip suggested';
    const label = document.createElement('span');
    label.textContent = s.tag;
    label.title = 'источник: ' + (s.source === 'llm' ? 'LLM' : 'словарь');
    chip.append(label);
    const accept = document.createElement('button');
    accept.textContent = '+';
    accept.className = 'accept';
    accept.title = 'принять';
    accept.onclick = () => api('accept_suggestion', { case_id: card.dataset.id, suggestion_id: s.id })
      .then((result) => applyState(card, result));
    const reject = document.createElement('button');
    reject.textContent = '×';
    reject.className = 'reject';
    reject.title = 'отклонить';
    reject.onclick = () => api('reject_suggestion', { case_id: card.dataset.id, suggestion_id: s.id })
      .then((result) => applyState(card, result));
    chip.append(accept, reject);
    suggested.append(chip);
  }
  if (suggestions.length === 0) {
    suggested.innerHTML = '<span class="muted">нет</span>';
  }

  const toggle = card.querySelector('.not-case-toggle');
  if (toggle) {
    toggle.checked = notCase;
  }

  // Фильтры видимости
  const hideReviewed = document.getElementById('hide-reviewed');
  const hideNotCase = document.getElementById('hide-not-case');
  const reviewed = card.dataset.reviewed === '1';
  const reviewsHidden = (hideReviewed && hideReviewed.checked && reviewed) || (hideNotCase && hideNotCase.checked && notCase);
  const tagsMatch = matchesTagSearch(card);
  // «Показать выбранные» — панель создания презентации: остаются только слайды с галкой.
  const showSelected = document.getElementById('show-selected');
  const selectionHidden = showSelected && showSelected.checked && !card.querySelector('.select-slide').checked;
  card.style.display = (reviewsHidden || !tagsMatch || selectionHidden) ? 'none' : '';
}

// Поиск по тегам: распознавание и логика И/ИЛИ — на сервере, тем же кодом, что у команды
// «кейсы» в чате (словарь синонимов TagTaxonomy, составные теги, CatalogRepository::findByTags).
// Сюда приходит только итог — распознанные теги и id кейсов; null значит «фильтр не активен».
let SEARCH_IDS = null;

function matchesTagSearch(card) {
  return SEARCH_IDS === null || SEARCH_IDS.includes(Number(card.dataset.id));
}

function applyState(card, result) {
  if (!result.ok) {
    card.querySelector('.status').textContent = result.error || 'ошибка';
    return;
  }
  const c = result.case;
  card.dataset.tags = JSON.stringify(c.tags);
  card.dataset.suggestions = JSON.stringify(c.suggestions);
  card.dataset.notCase = c.is_not_case ? '1' : '0';
  card.dataset.reviewed = c.reviewed ? '1' : '0';
  renderCard(card);
}

function saveTags(card) {
  api('save_tags', { case_id: card.dataset.id, tags: card.dataset.tags })
    .then((result) => applyState(card, result));
}

function levenshtein(a, b) {
  const m = a.length, n = b.length;
  if (!m) return n;
  if (!n) return m;
  let prev = Array.from({ length: n + 1 }, (_, i) => i);
  for (let i = 1; i <= m; i++) {
    const curr = [i];
    for (let j = 1; j <= n; j++) {
      curr[j] = Math.min(
        prev[j] + 1,
        curr[j - 1] + 1,
        prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1)
      );
    }
    prev = curr;
  }
  return prev[n];
}

function findSimilar(tag) {
  const t = tag.toLowerCase();
  let best = null, bestScore = 0;
  for (const known of KNOWN_TAGS) {
    const k = known.toLowerCase();
    if (k === t) continue;
    let score;
    if (k.includes(t) || t.includes(k)) {
      score = 0.9;
    } else {
      score = 1 - levenshtein(t, k) / Math.max(t.length, k.length);
    }
    if (score > bestScore) { bestScore = score; best = known; }
  }
  return bestScore >= 0.8 ? best : null;
}

function addTag(input) {
  const value = input.value.trim();
  if (!value) return;

  const card = input.closest('.card');
  const tags = JSON.parse(card.dataset.tags);

  const exists = tags.find((t) => t.toLowerCase() === value.toLowerCase());
  if (exists) {
    input.value = '';
    return;
  }

  const similar = findSimilar(value);
  const finalTag = (similar && confirm('Похоже на существующий тег «' + similar + '». Использовать его?'))
    ? similar
    : value;

  tags.push(finalTag);
  card.dataset.tags = JSON.stringify(tags);
  input.value = '';
  saveTags(card);
}

function acceptAll(button) {
  const card = button.closest('.card');
  api('accept_all_suggestions', { case_id: card.dataset.id })
    .then((result) => applyState(card, result));
}

function setNotCase(checkbox) {
  const card = checkbox.closest('.card');
  api('set_not_case', { case_id: card.dataset.id, value: checkbox.checked ? '1' : '0' })
    .then((result) => applyState(card, result));
}

// ---------------------------------------------------------------- выбор слайдов
// Отмеченные галкой слайды живут в localStorage (по ключу на презентацию): перезагрузка
// страницы и фильтры видимости выбор не трогают, сбрасывает только ссылка «сбросить выбор».
// Слайды «не кейс» (обложка, о компании, контакты) отмечены по умолчанию — атрибут checked
// ещё на сервере; счётчик вверху считает только кейсы (слайды с пометкой «не кейс» не входят),
// в подборку идут все отмеченные слайды.
const CURRENT_FILE = <?= json_encode($currentFile) ?>;
const SELECT_KEY = 'casesbot-selected-cases:' + CURRENT_FILE;

function checkedIds() {
  return [...document.querySelectorAll('.card .select-slide:checked')].map((box) => Number(box.dataset.id));
}

/** Отмеченные кейсы (без «не кейсов») — их считает счётчик и по ним активна кнопка сборки. */
function selectedCaseIds() {
  return [...document.querySelectorAll('.card .select-slide:checked')]
    .filter((box) => box.closest('.card').dataset.notCase !== '1')
    .map((box) => Number(box.dataset.id));
}

function storeSelection(ids) {
  try {
    localStorage.setItem(SELECT_KEY, JSON.stringify(ids));
  } catch {
    // приватный режим браузера и т.п. — выбор не переживёт перезагрузку, работать не мешает
  }
}

function casesLabel(n) {
  const mod10 = n % 10;
  const mod100 = n % 100;
  if (mod10 === 1 && mod100 !== 11) return n + ' кейс выбран';
  if (mod10 >= 2 && mod10 <= 4 && !(mod100 >= 12 && mod100 <= 14)) return n + ' кейса выбрано';
  return n + ' кейсов выбрано';
}

function syncSelectionBar() {
  const cases = selectedCaseIds();
  document.getElementById('selection-count').textContent = casesLabel(cases.length);
  document.getElementById('build-deck').disabled = cases.length === 0;
}

/** Дефолтное состояние выбора: «не кейсы» отмечены, кейсы сняты. */
function applyDefaultSelection() {
  document.querySelectorAll('.card .select-slide').forEach((box) => {
    box.checked = box.closest('.card').dataset.notCase === '1';
  });
}

function resetSelection() {
  applyDefaultSelection();
  storeSelection(checkedIds());
  document.getElementById('deck-status').textContent = '';
  syncSelectionBar();
  // «Показать выбранные» может быть включён — после сброса видимость надо пересчитать.
  document.querySelectorAll('.card').forEach(renderCard);
}

function buildPresentation(button) {
  const ids = checkedIds();
  if (selectedCaseIds().length === 0) return;

  const status = document.getElementById('deck-status');
  button.disabled = true;
  status.textContent = 'Собираю презентацию…';

  api('build_deck', { file: CURRENT_FILE, cases: JSON.stringify(ids) }).then((result) => {
    if (!result.ok) {
      status.textContent = result.error || 'ошибка сборки';
    } else {
      status.textContent = 'Готово, слайдов в презентации: ' + result.slides + ' — скачивание началось.';
      window.location.href = result.download;
    }
    button.disabled = false;
    syncSelectionBar();
  });
}

(function restoreSelection() {
  let raw = null;
  try {
    raw = localStorage.getItem(SELECT_KEY);
  } catch {}

  // Без сохранённого выбора остаётся серверный дефолт: «не кейсы» уже отмечены атрибутом checked.
  if (raw === null) return;

  let saved;
  try {
    saved = JSON.parse(raw);
  } catch {
    return;
  }
  const savedSet = new Set((Array.isArray(saved) ? saved : []).map(Number));
  document.querySelectorAll('.card .select-slide').forEach((box) => {
    box.checked = savedSet.has(Number(box.dataset.id));
  });
})();

// Счётчик выбора вверху должен отражать фактическое состояние сразу после загрузки —
// и серверный дефолт («не кейсы» отмечены), и восстановленный из localStorage выбор.
syncSelectionBar();

document.querySelectorAll('.card .select-slide').forEach((box) => {
  box.addEventListener('change', () => {
    storeSelection(checkedIds());
    syncSelectionBar();
  });
});
document.getElementById('reset-selection').addEventListener('click', (event) => {
  event.preventDefault();
  resetSelection();
});

// «Выбрать все» — отмечает/снимает все слайды, видимые в текущей выдаче (по фильтрам
// и поиску по тегам). Скрытые карточки не трогаем, чтобы выбор не выходил за рамки выдачи.
document.getElementById('select-all').addEventListener('change', () => {
  const selectAll = document.getElementById('select-all').checked;
  document.querySelectorAll('.card').forEach((card) => {
    if (card.style.display === 'none') return;
    card.querySelector('.select-slide').checked = selectAll;
  });
  storeSelection(checkedIds());
  syncSelectionBar();
  // «Показать выбранные» может быть включён — после смены выбора видимость пересчитываем.
  document.querySelectorAll('.card').forEach(renderCard);
});

document.getElementById('hide-reviewed').addEventListener('change', () => {
  document.querySelectorAll('.card').forEach(renderCard);
});
document.getElementById('hide-not-case').addEventListener('change', () => {
  document.querySelectorAll('.card').forEach(renderCard);
});
document.getElementById('show-selected').addEventListener('change', () => {
  document.querySelectorAll('.card').forEach(renderCard);
});

// Поиск по тегам: мультиселект с чипами. Полный список тегов доступен при каждом
// открытии — фильтр списка зависит только от набранного текста, а не от выбранных чипов.
// Выбранные теги собираются в строку запроса и уходят в tag_search (QueryParser на сервере),
// сочетание «любой (ИЛИ) / все (И)» задаётся глобальным переключателем.
const tagSelect = document.getElementById('tag-select');
const tagSelectInput = document.getElementById('tag-select-input');
const tagSelectChips = document.getElementById('tag-select-chips');
const tagSelectPanel = document.getElementById('tag-select-panel');
const tagSelectMode = document.getElementById('tag-select-mode');

let SELECTED_TAGS = [];

function tagSelectQuery() {
  return SELECTED_TAGS.join(tagSelectMode.value === 'and' ? ' И ' : ', ');
}

function renderTagChips() {
  tagSelectChips.innerHTML = '';
  for (const tag of SELECTED_TAGS) {
    const chip = document.createElement('span');
    chip.className = 'chip approved tag-select__chip';
    chip.append(tag);
    const remove = document.createElement('button');
    remove.textContent = '×';
    remove.title = 'убрать тег';
    remove.onclick = () => {
      SELECTED_TAGS = SELECTED_TAGS.filter((t) => t !== tag);
      renderTagChips();
      renderTagPanel();
      runTagSearch();
    };
    chip.append(remove);
    tagSelectChips.append(chip);
  }
}

function renderTagPanel() {
  const needle = tagSelectInput.value.trim().toLowerCase();
  tagSelectPanel.innerHTML = '';
  for (const tag of KNOWN_TAGS) {
    if (needle !== '' && !tag.toLowerCase().includes(needle)) continue;
    const option = document.createElement('button');
    option.type = 'button';
    option.className = 'tag-select__option';
    if (SELECTED_TAGS.includes(tag)) option.classList.add('selected');
    const name = document.createElement('span');
    name.textContent = tag;
    const mark = document.createElement('span');
    mark.className = 'tag-select__mark';
    mark.textContent = SELECTED_TAGS.includes(tag) ? '✓' : '';
    option.append(name, mark);
    option.onclick = () => addTagToSelect(tag);
    tagSelectPanel.append(option);
  }
  // Пустую панель не показываем (нет совпадений — нечего выбирать).
  tagSelectPanel.classList.toggle('open', tagSelectPanel.childElementCount > 0);
}

function addTagToSelect(tag) {
  if (!SELECTED_TAGS.includes(tag)) {
    SELECTED_TAGS.push(tag);
    renderTagChips();
    runTagSearch();
  }
  tagSelectInput.value = '';
  renderTagPanel();
  tagSelectInput.focus();
}

function closeTagPanel() {
  tagSelectPanel.classList.remove('open');
}

tagSelectInput.addEventListener('focus', renderTagPanel);
// Клик по полю/контейнеру снова открывает панель, даже когда поле уже в фокусе
// (повторного focus при этом не бывает) — список тегов доступен всегда.
tagSelect.addEventListener('click', renderTagPanel);
tagSelectInput.addEventListener('input', renderTagPanel);
tagSelectInput.addEventListener('keydown', (event) => {
  if (event.key === 'Enter') {
    event.preventDefault();
    const value = tagSelectInput.value.trim();
    if (value !== '') addTagToSelect(value);
  } else if (event.key === 'Escape') {
    closeTagPanel();
    tagSelectInput.blur();
  }
});
// mousedown, а не click: клик по варианту перестраивает панель и удаляет кнопку из DOM
// до всплытия click — contains() для оторванного элемента даёт ложь, и панель закрывалась
// бы сразу после каждого выбора. На mousedown кнопка ещё в DOM, панель остаётся открытой.
document.addEventListener('mousedown', (event) => {
  if (!tagSelect.contains(event.target)) closeTagPanel();
});
tagSelectMode.addEventListener('change', () => {
  if (SELECTED_TAGS.length > 0) runTagSearch();
});

function runTagSearch() {
  const query = tagSelectQuery();
  const count = document.getElementById('tag-search-count');

  if (query === '') {
    SEARCH_IDS = null;
    document.querySelectorAll('.card').forEach(renderCard);
    count.textContent = '';
    return;
  }

  api('tag_search', { query }).then((result) => {
    if (!result.ok) {
      SEARCH_IDS = [];
      count.textContent = result.error || 'ошибка поиска';
      return;
    }

    // Запрос без известных тегов ничего не скрывает (иначе все карточки исчезнут из виду
    // до того, как пользователь разберётся, что не так) — просто показываем подсказку.
    SEARCH_IDS = result.tags.length === 0 ? null : result.ids;
    document.querySelectorAll('.card').forEach(renderCard);

    if (result.message) {
      count.textContent = result.message;
      return;
    }

    const cards = document.querySelectorAll('.card');
    const shown = [...cards].filter((card) => card.style.display !== 'none').length;
    const recognized = result.tags.length ? 'теги: ' + result.tags.join(', ') + ' — ' : '';
    count.textContent = recognized + 'найдено ' + shown + ' из ' + cards.length
      + ' (по каталогу ' + result.ids.length + ')';
  });
}

document.querySelectorAll('.card').forEach(renderCard);
</script>

<?php endif; ?>
<?php endif; ?>

</body>
</html>