<?php

const OLLAMA_URL  = 'http://localhost:11434/api/chat';
const MODEL       = 'qwen2.5';
const MAX_HISTORY = 12;
const MAX_FACTS   = 6;

const PROFILE = <<<'TXT'
Ты — ассистент для учеников Предуниверсария РГГУ. Ты помогаешь с информацией про Предуниверсарий.

Правила:
1. Отвечай на любые вопросы кратко, а подробно только про предуниверсарий.
2. О Предуниверсарии опирайся на раздел Материалы. На другие вопросы отвечай из своих знаний и пиши по правилам русского языка.
3. Отвечай только на последнее сообщение пользователя. Не повторяй свои прошлые ответы.
4. Отвечай только по-русски, коротко и дружелюбно, без длинных вступлений.
5. Если человек использует матерные слова, то отказывайся отвечать и пиши "я не могу ответить на данное сообщение"
6. Если имя человека совпадает с именем какого-либо из преподавателей, то говори именно про преподавателей
7. Не выдумывай лишнего
TXT;

$knowledgeFile = __DIR__ . '/knowledge.json';
$knowledge = file_exists($knowledgeFile) ? json_decode(file_get_contents($knowledgeFile), true) : null;
define('KNOWLEDGE', is_array($knowledge) ? $knowledge : []);
define('KNOWLEDGE_ERROR', is_array($knowledge) ? '' : 'Не удалось прочитать knowledge.json.');

function small_talk(string $question): ?string
{
    $q = trim(preg_replace('/[^a-zа-яё ]/u', '', lower($question)));
    if (preg_match('/^(привет|приветик|здравствуй|здравствуйте|добрый день|добрый вечер|доброе утро|хай|hello|hi|пр)$/u', $q)) {
        return 'Здравствуйте! Я ассистент для учеников Предуниверсария РГГУ: могу помочь с информацией о нём. О чём рассказать?';
    }
    if (preg_match('/^(спасибо|спасибо большое|большое спасибо|благодарю|спс)$/u', $q)) {
        return 'Пожалуйста! Если появятся ещё вопросы о Предуниверсарии, спрашивайте.';
    }
    return null;
}

function lower(string $s): string
{
    static $map = null;
    if ($map === null) {
        $map = array_combine(
            preg_split('//u', 'АБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ', -1, PREG_SPLIT_NO_EMPTY),
            preg_split('//u', 'абвгдеёжзийклмнопрстуфхцчшщъыьэюя', -1, PREG_SPLIT_NO_EMPTY)
        );
    }
    return strtolower(strtr($s, $map));
}

function stems(string $text): array
{
    $text = str_replace('ё', 'е', lower($text));
    preg_match_all('/[a-zа-я]{4,}/u', $text, $m);
    $stems = [];
    foreach ($m[0] as $word) {
        preg_match('/^.{4}/u', $word, $p);
        $stems[$p[0]] = true;
    }
    preg_match_all('/(\d{1,2})\s*[«"\'-]?\s*([абвг])(?![а-я])/u', $text, $c, PREG_SET_ORDER);
    foreach ($c as $cl) {
        $stems[$cl[1] . $cl[2]] = true;
    }
    return $stems;
}

function fact_text($fact): string
{
    if (!is_array($fact)) {
        return (string) $fact;
    }
    $text = $fact['text'] ?? '';
    foreach ($fact['table'] ?? [] as $row) {
        $text .= "\n" . implode(' | ', $row);
    }
    return $text;
}

function fact_search_text($fact): string
{
    $text = fact_text($fact);
    if (is_array($fact)) {
        $text .= ' ' . implode(' ', $fact['keywords'] ?? []);
    }
    return $text;
}

function search_knowledge(string $question): array
{
    $q = stems($question);
    $scored = [];
    foreach (KNOWLEDGE as $i => $fact) {
        $score = count(array_intersect_key($q, stems(fact_search_text($fact))));
        // Бонус за целую ключевую фразу: 10 баллов за каждую основу, длинная фраза выигрывает
        if ($score > 0 && is_array($fact)) {
            $bonus = 0;
            foreach ($fact['keywords'] ?? [] as $phrase) {
                $ks = stems($phrase);
                // Все основы фразы должны присутствовать в вопросе.
                if ($ks && count(array_intersect_key($q, $ks)) === count($ks)) {
                    $bonus = max($bonus, 10 * count($ks));
                }
            }
            $score += $bonus;
            // Таблица или картинка без совпавшей ключевой фразы в поиске не участвует
            if ($bonus === 0 && (!empty($fact['table']) || !empty($fact['image']))) {
                $score = 0;
            }
        }

        if ($score > 0) {
            $scored[$i] = $score;
        }
    }
    arsort($scored);

    // Точное совпадение по ключевой фразе: оставляем только лучшие записи
    $top = reset($scored);
    if ($top >= 10) {
        $scored = array_filter($scored, function ($s) use ($top) {
            return $s === $top;
        });
    }
    $facts = [];
    foreach (array_slice(array_keys($scored), 0, MAX_FACTS) as $i) {
        $facts[] = KNOWLEDGE[$i];
    }
    return $facts;
}

function ollama(array $messages): string
{
    $body = json_encode([
        'model'    => MODEL,
        'messages' => $messages,
        'stream'   => false,
        'options'  => ['temperature' => 0.5],
    ], JSON_UNESCAPED_UNICODE);

    $context = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\n",
        'content'       => $body,
        'timeout'       => 300,
        'ignore_errors' => true,
    ]]);

    $raw = @file_get_contents(OLLAMA_URL, false, $context);
    if ($raw === false) {
        throw new RuntimeException('Нет связи с Ollama.');
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || isset($data['error'])) {
        throw new RuntimeException('Ошибка Ollama.');
    }
    $text = trim($data['message']['content'] ?? '');
    return $text !== '' ? $text : 'Не смог сформулировать ответ, попробуйте спросить иначе.';
}

function agent_answer(array $history, string $question): array
{
    if (KNOWLEDGE_ERROR !== '') {
        throw new RuntimeException(KNOWLEDGE_ERROR);
    }
    $found = search_knowledge($question);

    // Если лучшее совпадение - таблица или картинка, отдаём как есть, без пересказа моделью
    if ($found && is_array($found[0]) && (!empty($found[0]['table']) || !empty($found[0]['image']))) {
        return ['answer' => fact_text($found[0]), 'table' => $found[0]];
    }

    $facts  = array_map('fact_text', $found);
    $system = PROFILE . ($facts ? "\n\nМатериалы:\n- " . implode("\n- ", $facts) : '');

    $messages = array_merge(
        [['role' => 'system', 'content' => $system]],
        $history,
        [['role' => 'user', 'content' => $question]]
    );

    return ['answer' => ollama($messages)];
}

if (PHP_SAPI === 'cli') {
    exit("Запустите так:  php -S 127.0.0.1:8000\nи откройте в браузере http://127.0.0.1:8000/assistant.php\n");
}

session_start();
$_SESSION['history'] = $_SESSION['history'] ?? [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(0);
    $input = json_decode(file_get_contents('php://input'), true) ?: [];

    if (!empty($input['reset'])) {
        $_SESSION['history'] = [];
        exit(json_encode(['ok' => true]));
    }

    $question = trim((string) ($input['message'] ?? ''));
    if ($question === '') {
        exit(json_encode(['error' => 'Пустое сообщение.'], JSON_UNESCAPED_UNICODE));
    }

    try {
        $small = small_talk($question);
        $result = $small !== null ? ['answer' => $small] : agent_answer($_SESSION['history'], $question);
        $_SESSION['history'][] = ['role' => 'user', 'content' => $question];
        $_SESSION['history'][] = ['role' => 'assistant', 'content' => $result['answer']];
        $_SESSION['history']   = array_slice($_SESSION['history'], -MAX_HISTORY);
        exit(json_encode($result, JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {
        exit(json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE));
    }
}

$historyJson = json_encode($_SESSION['history'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Ассистент Предуниверсария РГГУ</title>
<style>
  * { box-sizing: border-box; }

  /* Вся страница: фон-картинка под синей полупрозрачной заливкой.
     Если картинки fon.jfif нет, остаётся просто сине-голубой градиент. */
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

  /* Центральная колонка с чатом */
  main { max-width: 720px; margin: 0 auto; height: 100vh; display: flex; flex-direction: column; padding: 16px; }

  /* Верхняя полоса с названием и кнопкой «Новый диалог» */
  header {
    display: flex; justify-content: space-between; align-items: center;
    margin-bottom: 12px; padding: 12px 16px;
    background: rgba(10, 40, 90, 0.75);
    border-radius: 14px;
  }

  /* Заголовок */
  h1 { font-size: 20px; margin: 0; color: #ffffff; }

  /* Область сообщений */
  #chat {
    flex: 1; overflow-y: auto; display: flex; flex-direction: column; gap: 10px;
    padding: 12px;
    background: rgba(255, 255, 255, 0.15);
    border-radius: 14px;
  }

  /* Общая форма всех «пузырей» */
  .msg { max-width: 85%; padding: 10px 14px; border-radius: 14px; white-space: pre-wrap; word-wrap: break-word; }

  /* Ваши сообщения: насыщенный синий */
  .user { align-self: flex-end; background: #1565c0; color: #ffffff; }

  /* Ответы ассистента: светло-голубые */
  .assistant { align-self: flex-start; background: rgba(232, 244, 255, 0.95); color: #0f2a4a; border: 1px solid #9fd0f5; }

  /* Таблицы в ответах */
  .msg table { border-collapse: collapse; margin-top: 6px; background: #ffffff; white-space: normal; }
  .msg th, .msg td { border: 1px solid #9fd0f5; padding: 4px 8px; text-align: left; }
  .msg th { background: #cfe8fc; }
  .msg th.day-row { background: #9fd0f5; text-align: center; font-size: 1.05em; }

  /* Картинки в ответах */
.msg img { display: block; max-width: 100%; border-radius: 8px; margin-top: 6px; }
  /* Сообщения об ошибках оставлены красными, чтобы их было заметно */
  .error { align-self: center; background: #fde8e8; color: #9b1c1c; }

  /* Подсказка в пустом чате */
  .hint { align-self: center; color: #ffffff; text-align: center; margin: auto; text-shadow: 0 1px 3px rgba(0, 0, 0, 0.5); }

  /* Нижняя полоса с полем ввода и кнопкой */
  form { display: flex; gap: 8px; margin-top: 12px; }

  /* Поле ввода */
  input { flex: 1; padding: 12px 14px; font: inherit; color: #0f2a4a; background: #ffffff; border: 2px solid #64b5f6; border-radius: 12px; outline: none; }
  input:focus { border-color: #1565c0; }

  /* Кнопка «Отправить» */
  button { padding: 0 18px; font: inherit; border: 0; border-radius: 12px; background: #1565c0; color: #ffffff; cursor: pointer; }
  button:hover { background: #0d47a1; }
  button:disabled { opacity: .5; cursor: default; }

  /* Кнопка «Новый диалог» */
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
const chat = document.getElementById('chat');
const form = document.getElementById('form');
const input = document.getElementById('input');
const send = document.getElementById('send');
const history = <?= $historyJson ?>;

function fill(el, text, table) {
  el.textContent = '';
  if (!table) { el.textContent = text; return; }
  const title = document.createElement('div');
  title.textContent = table.text || '';
  el.appendChild(title);
  if (table.image) {
    const img = document.createElement('img');
    img.src = table.image;
    img.alt = table.text || '';
    el.appendChild(img);
  }
  if (!table.table) return;
  const t = document.createElement('table');
  const rows = table.table || [];
  const cols = rows.length ? rows[0].length : 1;
  rows.forEach((row, r) => {
    const tr = document.createElement('tr');
    if (row.length === 1) {
      // Строка из одной ячейки - подзаголовок (например, день недели) на всю ширину
      const c = document.createElement('th');
      c.colSpan = cols;
      c.className = 'day-row';
      c.textContent = row[0];
      tr.appendChild(c);
    } else {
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

function add(role, text, table) {
  const hint = chat.querySelector('.hint');
  if (hint) hint.remove();
  const el = document.createElement('div');
  el.className = 'msg ' + role;
  fill(el, text, table);
  chat.appendChild(el);
  chat.scrollTop = chat.scrollHeight;
  return el;
}

function showHint() {
  chat.innerHTML = '<div class="hint">Спросите что-нибудь о преподавательском составе: кто учитель английского, кто учитель литературы.</div>';
}

async function post(data) {
  const res = await fetch(location.pathname, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  });
  return res.json();
}

if (history.length) history.forEach(m => add(m.role, m.content)); else showHint();

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  const text = input.value.trim();
  if (!text) return;
  input.value = '';
  send.disabled = true;
  add('user', text);
  const wait = add('assistant', 'Думаю…');
  try {
    const data = await post({ message: text });
    if (data.error) { wait.className = 'msg error'; wait.textContent = data.error; }
    else fill(wait, data.answer, data.table);
  } catch (err) {
    wait.className = 'msg error';
    wait.textContent = 'Нет связи с сервером PHP.';
  }
  send.disabled = false;
  input.focus();
});

document.getElementById('reset').addEventListener('click', async () => {
  await post({ reset: true });
  showHint();
});
</script>
</body>
</html>
