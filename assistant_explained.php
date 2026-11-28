<?php
/*
 * АССИСТЕНТ ПРЕДУНИВЕРСАРИЯ РГГУ - версия с подробными комментариями.
 *
 * КАК ЭТО РАБОТАЕТ (общая схема):
 *   1. Ученик пишет вопрос в чате (браузер).
 *   2. Браузер отправляет вопрос на этот же PHP-файл (POST-запрос).
 *   3. PHP сначала проверяет, не «болтовня» ли это (привет / спасибо).
 *   4. Если нет - ищет подходящие записи в файле knowledge.json.
 *   5. Если нашлась таблица (расписание) - отдаёт её как есть.
 *   6. Иначе отправляет вопрос + найденные факты нейросети Ollama,
 *      и она формулирует ответ.
 *   7. Ответ возвращается в браузер и показывается в чате.
 *
 * ЗАПУСК:  php -S 127.0.0.1:8000
 *          и открыть http://127.0.0.1:8000/assistant_explained.php
 * НУЖНО:   запущенная Ollama с моделью qwen2.5 и файл knowledge.json рядом.
 */


/* ============================================================
 * 1. НАСТРОЙКИ (константы - значения, которые не меняются)
 * ============================================================ */

// Адрес, по которому Ollama принимает сообщения для чата.
const OLLAMA_URL  = 'http://localhost:11434/api/chat';

// Какая модель нейросети используется.
const MODEL       = 'qwen2.5';

// Сколько последних сообщений помнит ассистент (вопрос + ответ = 2 сообщения).
const MAX_HISTORY = 12;

// Сколько записей из базы знаний максимум передаём нейросети.
const MAX_FACTS   = 6;

// «Характер» ассистента: правила, которые нейросеть читает перед каждым ответом.
// <<<'TXT' ... TXT; - это heredoc: многострочный текст без экранирования.
const PROFILE = <<<'TXT'
Ты - ассистент для учеников Предуниверсария РГГУ. Ты помогаешь с информацией про Предуниверсарий.

Правила:
1. Отвечай на любые вопросы кратко, а подробно только про предуниверсарий.
2. О Предуниверсарии опирайся на раздел Материалы. На другие вопросы отвечай из своих знаний и пиши по правилам русского языка.
3. Отвечай только на последнее сообщение пользователя. Не повторяй свои прошлые ответы.
4. Отвечай только по-русски, коротко и дружелюбно, без длинных вступлений.
5. Если человек использует матерные слова, то отказывайся отвечать и пиши "я не могу ответить на данное сообщение"
6. Если имя человека совпадает с именем какого-либо из преподавателей, то говори именно про преподавателей
7. Не выдумывай лишнего
TXT;


/* ============================================================
 * 2. ЗАГРУЗКА БАЗЫ ЗНАНИЙ (knowledge.json)
 * ============================================================ */

// __DIR__ - папка, где лежит этот PHP-файл. Ищем knowledge.json рядом.
$knowledgeFile = __DIR__ . '/knowledge.json';

// Если файл есть - читаем и превращаем JSON в PHP-массив (true = массивы, а не объекты).
// Если файла нет - null.
$knowledge = file_exists($knowledgeFile)
    ? json_decode(file_get_contents($knowledgeFile), true)
    : null;

// define() создаёт глобальную константу, доступную внутри любой функции.
// KNOWLEDGE - сама база (или пустой массив, если не прочиталась).
define('KNOWLEDGE', is_array($knowledge) ? $knowledge : []);
// KNOWLEDGE_ERROR - текст ошибки, если база не загрузилась (иначе пустая строка).
define('KNOWLEDGE_ERROR', is_array($knowledge) ? '' : 'Не удалось прочитать knowledge.json.');


/* ============================================================
 * 3. ВСПОМОГАТЕЛЬНЫЕ ФУНКЦИИ ДЛЯ ТЕКСТА
 * ============================================================ */

/**
 * Переводит текст в нижний регистр (ПРИВЕТ -> привет).
 * mb_strtolower понимает кириллицу, обычный strtolower - нет.
 * (Нужно расширение mbstring - оно включено почти везде.)
 */
function lower(string $s): string
{
    return mb_strtolower($s, 'UTF-8');
}

/**
 * «Болтовня»: простые приветствия и благодарности.
 * На них отвечаем сразу, не обращаясь ни к базе, ни к нейросети - это быстро.
 * Возвращает готовый ответ или null, если это не болтовня.
 */
function small_talk(string $question): ?string
{
    // 1) нижний регистр; 2) выкидываем всё, кроме букв и пробелов
    // (знаки препинания, смайлики); 3) обрезаем пробелы по краям.
    $q = trim(preg_replace('/[^a-zа-яё ]/u', '', lower($question)));

    // Фраза целиком (^ ... $) должна быть одним из приветствий.
    if (preg_match('/^(привет|приветик|здравствуй|здравствуйте|добрый день|добрый вечер|доброе утро|хай|hello|hi|пр)$/u', $q)) {
        return 'Здравствуйте! Я ассистент для учеников Предуниверсария РГГУ: могу помочь с информацией о нём. О чём рассказать?';
    }
    // То же для благодарностей.
    if (preg_match('/^(спасибо|спасибо большое|большое спасибо|благодарю|спс)$/u', $q)) {
        return 'Пожалуйста! Если появятся ещё вопросы о Предуниверсарии, спрашивайте.';
    }
    return null; // не болтовня - ищем дальше
}

/**
 * «Основы» слов: берём первые 4 буквы каждого слова.
 * Так «историю», «истории», «история» превращаются в одну основу «исто»,
 * и поиск находит слова в разных падежах без сложной лингвистики.
 * Дополнительно распознаём классы: «11 «А»» -> основа «11а».
 *
 * Возвращает массив вида ['исто' => true, '11а' => true].
 * Ключи массива - это сами основы (так удобно сравнивать два набора).
 */
function stems(string $text): array
{
    // нижний регистр, и «ё» заменяем на «е», чтобы не путаться
    $text = str_replace('ё', 'е', lower($text));

    // Находим все слова из 4+ букв (короткие вроде «и», «в», «на» игнорируем).
    preg_match_all('/[a-zа-я]{4,}/u', $text, $m);

    $stems = [];
    foreach ($m[0] as $word) {
        preg_match('/^.{4}/u', $word, $p); // первые 4 символа слова
        $stems[$p[0]] = true;
    }

    // Класс: 1-2 цифры, затем (необязательно) кавычка «, " ' или дефис,
    // затем буква а/б/в/г, после которой не идёт ещё одна буква.
    preg_match_all('/(\d{1,2})\s*[«"\'-]?\s*([абвг])(?![а-я])/u', $text, $c, PREG_SET_ORDER);
    foreach ($c as $cl) {
        $stems[$cl[1] . $cl[2]] = true; // например '11' . 'а' = '11а'
    }
    return $stems;
}

/**
 * Превращает запись базы в обычный текст.
 * Запись может быть строкой ("Зарапин - учитель истории")
 * или массивом с полями text / keywords / table / image.
 * Для таблицы каждая строка склеивается через « | », например:
 *   1 | 10:00-10:40 | Математика | Буранова Ю. Н. | 6
 */
function fact_text($fact): string
{
    if (!is_array($fact)) {
        return (string) $fact;          // просто строка
    }
    $text = $fact['text'] ?? '';        // ?? '' - если поля нет, берём пустую строку
    foreach ($fact['table'] ?? [] as $row) {
        $text .= "\n" . implode(' | ', $row);
    }
    return $text;
}

/**
 * Текст записи для ПОИСКА: обычный текст + ключевые слова (keywords).
 * Ключевые слова помогают найти запись, даже если их нет в самом тексте.
 */
function fact_search_text($fact): string
{
    $text = fact_text($fact);
    if (is_array($fact)) {
        $text .= ' ' . implode(' ', $fact['keywords'] ?? []);
    }
    return $text;
}


/* ============================================================
 * 4. ПОИСК ПО БАЗЕ ЗНАНИЙ
 * ============================================================ */

/**
 * Ищет в базе записи, подходящие к вопросу. Возвращает до MAX_FACTS записей,
 * самые подходящие - первыми.
 *
 * Как считаются баллы записи:
 *   - 1 балл за каждую общую основу слова у вопроса и записи;
 *   - БОНУС: если все основы какой-то ключевой фразы записи есть в вопросе,
 *     даётся 10 баллов за каждую основу. Поэтому «расписание 11 А вторник»
 *     (3 основы = 30 баллов) выигрывает у «расписание 11 А» (2 основы = 20).
 *   - таблицы и картинки БЕЗ совпавшей ключевой фразы не участвуют вообще,
 *     чтобы случайное слово не вытащило огромную таблицу.
 */
function search_knowledge(string $question): array
{
    $q = stems($question);   // основы вопроса
    $scored = [];            // [номер записи => баллы]

    foreach (KNOWLEDGE as $i => $fact) {
        // array_intersect_key оставляет только общие ключи (основы); count - сколько их.
        $score = count(array_intersect_key($q, stems(fact_search_text($fact))));

        if ($score > 0 && is_array($fact)) {
            $bonus = 0;
            foreach ($fact['keywords'] ?? [] as $phrase) {
                $ks = stems($phrase);
                // Фраза «сработала», если ВСЕ её основы есть в вопросе.
                if ($ks && count(array_intersect_key($q, $ks)) === count($ks)) {
                    $bonus = max($bonus, 10 * count($ks)); // берём лучшую фразу
                }
            }
            $score += $bonus;

            // Таблица/картинка без совпавшей фразы - выбрасываем.
            if ($bonus === 0 && (!empty($fact['table']) || !empty($fact['image']))) {
                $score = 0;
            }
        }

        if ($score > 0) {
            $scored[$i] = $score;
        }
    }

    arsort($scored); // сортировка по баллам от большего к меньшему, ключи сохраняются

    // Если есть точное совпадение по ключевой фразе (10+ баллов),
    // оставляем только записи с максимальным счётом.
    $top = reset($scored); // первый (лучший) элемент
    if ($top >= 10) {
        $scored = array_filter($scored, function ($s) use ($top) {
            return $s === $top;
        });
    }

    // Берём первые MAX_FACTS записей и достаём их из базы по номеру.
    $facts = [];
    foreach (array_slice(array_keys($scored), 0, MAX_FACTS) as $i) {
        $facts[] = KNOWLEDGE[$i];
    }
    return $facts;
}


/* ============================================================
 * 5. ОБЩЕНИЕ С НЕЙРОСЕТЬЮ (Ollama)
 * ============================================================ */

/**
 * Отправляет список сообщений в Ollama и возвращает текст ответа.
 * $messages - массив вида [['role' => 'system'|'user'|'assistant', 'content' => '...'], ...]
 */
function ollama(array $messages): string
{
    // Тело запроса в формате JSON.
    $body = json_encode([
        'model'    => MODEL,
        'messages' => $messages,
        'stream'   => false,                  // ждём ответ целиком, а не по кусочкам
        'options'  => ['temperature' => 0.5], // 0 = строго и однообразно, 1 = творчески
    ], JSON_UNESCAPED_UNICODE);               // русские буквы не превращать в \u0412...

    // Настройки HTTP-запроса: метод POST, JSON, ждать до 300 секунд.
    $context = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\n",
        'content'       => $body,
        'timeout'       => 300,
        'ignore_errors' => true, // не падать на кодах 4xx/5xx, ответ разберём сами
    ]]);

    // @ скрывает предупреждение PHP; ошибку обработаем ниже сами.
    $raw = @file_get_contents(OLLAMA_URL, false, $context);
    if ($raw === false) {
        throw new RuntimeException('Нет связи с Ollama.'); // Ollama не запущена
    }

    $data = json_decode($raw, true);
    if (!is_array($data) || isset($data['error'])) {
        throw new RuntimeException('Ошибка Ollama.');
    }

    // Текст ответа лежит в message.content.
    $text = trim($data['message']['content'] ?? '');
    return $text !== '' ? $text : 'Не смог сформулировать ответ, попробуйте спросить иначе.';
}

/**
 * Главная логика: получает историю чата и новый вопрос, возвращает ответ.
 * Результат - массив: ['answer' => 'текст'] или ['answer' => ..., 'table' => запись].
 */
function agent_answer(array $history, string $question): array
{
    // Если база не загрузилась - сообщаем об этом (покажется красным в чате).
    if (KNOWLEDGE_ERROR !== '') {
        throw new RuntimeException(KNOWLEDGE_ERROR);
    }

    $found = search_knowledge($question);

    // Если лучшая найденная запись - таблица или картинка, отдаём её как есть:
    // нейросеть могла бы исказить расписание, поэтому она тут не нужна.
    if ($found && is_array($found[0]) && (!empty($found[0]['table']) || !empty($found[0]['image']))) {
        return ['answer' => fact_text($found[0]), 'table' => $found[0]];
    }

    // Иначе готовим запрос к нейросети.
    // Найденные факты превращаем в строки и подклеиваем к правилам как раздел «Материалы».
    $facts  = array_map('fact_text', $found);
    $system = PROFILE . ($facts ? "\n\nМатериалы:\n- " . implode("\n- ", $facts) : '');

    // Порядок сообщений: правила (system) -> прошлые реплики -> новый вопрос.
    $messages = array_merge(
        [['role' => 'system', 'content' => $system]],
        $history,
        [['role' => 'user', 'content' => $question]]
    );

    return ['answer' => ollama($messages)];
}


/* ============================================================
 * 6. ОБРАБОТКА ЗАПРОСОВ ОТ БРАУЗЕРА
 * ============================================================ */

// Если файл запустили из консоли (php assistant.php), а не через веб-сервер -
// подсказываем, как запускать правильно.
if (PHP_SAPI === 'cli') {
    exit("Запустите так:  php -S 127.0.0.1:8000\nи откройте в браузере http://127.0.0.1:8000/assistant_explained.php\n");
}

// Сессия хранит историю разговора отдельно для каждого посетителя (через cookie).
session_start();
$_SESSION['history'] = $_SESSION['history'] ?? [];

// POST - это запрос из JavaScript (вопрос или «Новый диалог»).
// Обычное открытие страницы - GET, его обработает HTML ниже.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8'); // отвечаем JSON-ом
    set_time_limit(0); // нейросеть может думать долго - не обрывать скрипт

    // Тело запроса приходит в виде JSON-текста.
    $input = json_decode(file_get_contents('php://input'), true) ?: [];

    // Кнопка «Новый диалог»: очищаем историю.
    if (!empty($input['reset'])) {
        $_SESSION['history'] = [];
        exit(json_encode(['ok' => true]));
    }

    // Вопрос пользователя; trim убирает пробелы по краям.
    $question = trim((string) ($input['message'] ?? ''));
    if ($question === '') {
        exit(json_encode(['error' => 'Пустое сообщение.'], JSON_UNESCAPED_UNICODE));
    }

    try {
        // Сначала «болтовня», если нет - полноценный поиск и ответ.
        $small  = small_talk($question);
        $result = $small !== null
            ? ['answer' => $small]
            : agent_answer($_SESSION['history'], $question);

        // Запоминаем вопрос и ответ в истории.
        $_SESSION['history'][] = ['role' => 'user',      'content' => $question];
        $_SESSION['history'][] = ['role' => 'assistant', 'content' => $result['answer']];
        // Оставляем только последние MAX_HISTORY сообщений (минус = с конца).
        $_SESSION['history']   = array_slice($_SESSION['history'], -MAX_HISTORY);

        exit(json_encode($result, JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {
        // Любая ошибка уходит в браузер текстом, а не «белым экраном».
        exit(json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE));
    }
}

// История для страницы (чтобы после обновления чат не пропадал).
// JSON_HEX_* защищают от вставки тегов <script> внутри сообщений.
$historyJson = json_encode($_SESSION['history'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Ассистент Предуниверсария РГГУ</title>
<style>
  /* padding не увеличивает ширину блоков - так проще считать размеры */
  * { box-sizing: border-box; }

  /* Фон: синяя заливка поверх картинки fon.jfif; если картинки нет - градиент */
  body {
    margin: 0;
    font: 16px/1.5 system-ui, sans-serif;
    color: #0f2a4a;
    background:
      linear-gradient(160deg, rgba(14, 58, 120, 0.55), rgba(56, 160, 230, 0.35)),
      url(fon.jfif) center/cover no-repeat fixed,
      linear-gradient(160deg, #0e3a78, #38a0e6);
    background-attachment: fixed;
  }

  /* Центральная колонка: на всю высоту окна, элементы друг под другом */
  main { max-width: 720px; margin: 0 auto; height: 100vh; display: flex; flex-direction: column; padding: 16px; }

  /* Верхняя полоса: заголовок слева, кнопка справа */
  header {
    display: flex; justify-content: space-between; align-items: center;
    margin-bottom: 12px; padding: 12px 16px;
    background: rgba(10, 40, 90, 0.75);
    border-radius: 14px;
  }
  h1 { font-size: 20px; margin: 0; color: #ffffff; }

  /* Область сообщений: занимает всё свободное место, прокручивается */
  #chat {
    flex: 1; overflow-y: auto; display: flex; flex-direction: column; gap: 10px;
    padding: 12px;
    background: rgba(255, 255, 255, 0.15);
    border-radius: 14px;
  }

  /* «Пузырь» сообщения. pre-wrap сохраняет переносы строк из ответа */
  .msg { max-width: 85%; padding: 10px 14px; border-radius: 14px; white-space: pre-wrap; word-wrap: break-word; }
  .user      { align-self: flex-end;   background: #1565c0; color: #ffffff; }  /* справа */
  .assistant { align-self: flex-start; background: rgba(232, 244, 255, 0.95); color: #0f2a4a; border: 1px solid #9fd0f5; }

  /* Таблицы в ответах */
  .msg table { border-collapse: collapse; margin-top: 6px; background: #ffffff; white-space: normal; }
  .msg th, .msg td { border: 1px solid #9fd0f5; padding: 4px 8px; text-align: left; }
  .msg th { background: #cfe8fc; }
  /* Подзаголовок дня недели внутри таблицы */
  .msg th.day-row { background: #9fd0f5; text-align: center; font-size: 1.05em; }

  .msg img { display: block; max-width: 100%; border-radius: 8px; margin-top: 6px; }

  /* Ошибки - красные, чтобы бросались в глаза */
  .error { align-self: center; background: #fde8e8; color: #9b1c1c; }

  /* Подсказка в пустом чате */
  .hint { align-self: center; color: #ffffff; text-align: center; margin: auto; text-shadow: 0 1px 3px rgba(0, 0, 0, 0.5); }

  /* Нижняя полоса: поле ввода + кнопка */
  form { display: flex; gap: 8px; margin-top: 12px; }
  input { flex: 1; padding: 12px 14px; font: inherit; color: #0f2a4a; background: #ffffff; border: 2px solid #64b5f6; border-radius: 12px; outline: none; }
  input:focus { border-color: #1565c0; }

  button { padding: 0 18px; font: inherit; border: 0; border-radius: 12px; background: #1565c0; color: #ffffff; cursor: pointer; }
  button:hover { background: #0d47a1; }
  button:disabled { opacity: .5; cursor: default; }  /* пока ждём ответ */

  #reset { background: none; color: #90caf9; padding: 6px 0; }
  #reset:hover { background: none; color: #ffffff; }
</style>
</head>
<body>
<main>
  <header>
    <h1>Ассистент Предуниверсария РГГУ</h1>
    <button id="reset" type="button">Новый диалог</button>
  </header>
  <div id="chat"></div>
  <form id="form">
    <input id="input" placeholder="Например: Кто ведет историю?" autocomplete="off" autofocus>
    <button id="send">Отправить</button>
  </form>
</main>

<script>
// Ссылки на элементы страницы, с которыми будем работать.
const chat  = document.getElementById('chat');
const form  = document.getElementById('form');
const input = document.getElementById('input');
const send  = document.getElementById('send');

// История чата из PHP (PHP подставляет сюда готовый JSON).
// Название "chatHistory", чтобы не затирать встроенный window.history.
const chatHistory = <?= $historyJson ?>;

/**
 * Заполняет «пузырь» el содержимым.
 *  text  - обычный текст ответа;
 *  table - запись из базы (если ответ - таблица/картинка).
 * Используем textContent, а не innerHTML: так текст не может вставить чужой HTML.
 */
function fill(el, text, table) {
  el.textContent = '';                         // очищаем пузырь
  if (!table) { el.textContent = text; return; }

  // Заголовок над таблицей, например «Расписание 11 «А» класса на вторник».
  const title = document.createElement('div');
  title.textContent = table.text || '';
  el.appendChild(title);

  // Картинка, если она есть в записи.
  if (table.image) {
    const img = document.createElement('img');
    img.src = table.image;
    img.alt = table.text || '';
    el.appendChild(img);
  }
  if (!table.table) return;                    // таблицы нет - закончили

  const t = document.createElement('table');
  const rows = table.table || [];
  const cols = rows.length ? rows[0].length : 1; // сколько колонок в таблице

  rows.forEach((row, r) => {                   // r - номер строки (0 = заголовок)
    const tr = document.createElement('tr');

    if (row.length === 1) {
      // Строка из ОДНОЙ ячейки - это подзаголовок дня («Понедельник»).
      // colSpan растягивает ячейку на все колонки.
      const c = document.createElement('th');
      c.colSpan = cols;
      c.className = 'day-row';
      c.textContent = row[0];
      tr.appendChild(c);
    } else {
      // Обычная строка: первая строка - заголовки (th), остальные - данные (td).
      row.forEach(cell => {
        const c = document.createElement(r === 0 ? 'th' : 'td');
        c.textContent = cell;
        tr.appendChild(c);
      });
    }
    t.appendChild(tr);
  });
  el.appendChild(t);
}

/** Добавляет сообщение в чат и прокручивает вниз. role: 'user' или 'assistant'. */
function add(role, text, table) {
  const hint = chat.querySelector('.hint');    // убираем подсказку, если она была
  if (hint) hint.remove();
  const el = document.createElement('div');
  el.className = 'msg ' + role;
  fill(el, text, table);
  chat.appendChild(el);
  chat.scrollTop = chat.scrollHeight;
  return el;                                   // вернём, чтобы потом заменить «Думаю…»
}

/** Подсказка в пустом чате. */
function showHint() {
  chat.innerHTML = '<div class="hint">Спросите что-нибудь о Предуниверсарии: кто учитель английского, какое расписание у 11 «А».</div>';
}

/** Отправляет данные на этот же PHP-файл и возвращает расшифрованный JSON-ответ. */
async function post(data) {
  const res = await fetch(location.pathname, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  });
  return res.json();
}

// При загрузке: показываем сохранённую историю или подсказку.
if (chatHistory.length) chatHistory.forEach(m => add(m.role, m.content)); else showHint();

// Нажатие «Отправить» или Enter.
form.addEventListener('submit', async (e) => {
  e.preventDefault();                          // не перезагружать страницу
  const text = input.value.trim();
  if (!text) return;                           // пустое не отправляем

  input.value = '';
  send.disabled = true;                        // блокируем кнопку, пока ждём ответ
  add('user', text);
  const wait = add('assistant', 'Думаю…');     // временный «пузырь»

  try {
    const data = await post({ message: text });
    if (data.error) {                          // ошибка с сервера - красный пузырь
      wait.className = 'msg error';
      wait.textContent = data.error;
    } else {
      fill(wait, data.answer, data.table);     // заменяем «Думаю…» на ответ
    }
  } catch (err) {                              // сервер вообще не ответил
    wait.className = 'msg error';
    wait.textContent = 'Нет связи с сервером PHP.';
  }
  send.disabled = false;
  input.focus();
});

// Кнопка «Новый диалог»: просим PHP очистить историю и показываем подсказку.
document.getElementById('reset').addEventListener('click', async () => {
  await post({ reset: true });
  showHint();
});
</script>
</body>
</html>
