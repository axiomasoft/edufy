"""Rebuild the standalone desk with Python 3. No server or packages required."""

import json
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parent


def has_report(directory, code):
    """Only existence is public. Do not copy report names, text or metadata."""
    prefix = re.compile(rf"Q0?{int(code[1:])}(?!\d)", re.IGNORECASE)
    for path in directory.glob("*"):
        if path.suffix.lower() not in {".docx", ".md"} or not prefix.match(path.stem):
            continue
        if path.is_file() and not path.is_symlink():
            with path.open("rb") as stream:
                if any(chunk.strip() for chunk in iter(lambda: stream.read(65536), b"")):
                    return True
    return False


def catalogue(root):
    entries = []
    section = None
    ids = set()
    assigned = set()
    topics = set()
    for line in (root / "INDEX.md").read_text(encoding="utf-8").splitlines():
        if line.startswith("## "):
            section = line[3:].strip()
        if not line.startswith("| [") or "](prompts/" not in line:
            continue
        link, wave, decisions, title, questions, goal, areas = (v.strip() for v in line.strip("|").split("|"))
        match = re.fullmatch(r"\[(Q\d\d)\]\(prompts/([\w-]+\.md)\)", link)
        if not match or not section or wave not in {"1", "2", "3"}:
            raise ValueError(f"Проверьте строку INDEX.md — {line}")
        code, name = match.groups()
        if code in ids or not name.startswith(code + "-"):
            raise ValueError(f"Дублирующийся или неверный ID — {code}")
        text = (root / "prompts" / name).read_text(encoding="utf-8")
        if not text.startswith(f"# {code} · {title}\n") or f"`# {code} · {title}`" not in text.partition("## Что вернуть")[2]:
            raise ValueError(f"Проверьте заголовки задания и отчёта — {name}")
        refs = re.findall(r"^### (DF-[A-Z]\d\d-[1-4])$", text, re.MULTILINE)
        if len(refs) != 4 or len(set(refs)) != 4 or refs != questions.split(", ") or assigned.intersection(refs):
            raise ValueError(f"Проверьте состав и уникальность вопросов — {name}")
        intro = text.partition("\n## ")[0]
        if decisions.split(", ") != re.findall(r"\bD\d\d\b", intro):
            raise ValueError(f"Проверьте коды решений — {name}")
        primary = areas.split(", ")
        if len(set(primary)) != len(primary) or topics.intersection(primary):
            raise ValueError(f"У темы два основных промпта — {areas}")
        topics.update(primary)
        assigned.update(refs)
        ids.add(code)
        entries.append(dict(code=code, name=name, wave=wave, decisions=decisions.split(", "), section=section,
                            title=title, questions=questions, topics=primary, goal=goal, text=text,
                            report=has_report(root / "outputs", code)))
    missing = {f.name for f in (root / "prompts").glob("*.md")} - {row["name"] for row in entries}
    if missing or not any(row["wave"] == "1" for row in entries):
        raise ValueError(f"Проверьте первую волну и файлы вне INDEX.md — {sorted(missing)}")
    expected = {f"{area}0{n}" for area in "KMCRTVBE" for n in range(1, 9)}
    if topics != expected:
        raise ValueError(f"Проверьте распределение тем — {sorted(topics ^ expected)}")
    return sorted(entries, key=lambda row: row["code"])


PAGE = r'''<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
<title>Исследования · AgenTools</title>
<style>
*{box-sizing:border-box}
:root{--ink:#17283b;--muted:#53667b;--line:#dce3eb;--blue:#184fc4;--green:#06694f;color-scheme:light}
body{margin:0;color:var(--ink);background:#fff;font:15px/1.45 system-ui,sans-serif}
button,input,select,textarea{font:inherit;color:inherit;min-width:0}
button,select{cursor:pointer}
button,input,select{background:white;border:1px solid #cdd7e3;border-radius:8px;padding:8px 11px}
button{font-weight:550}
button:hover,select:hover{border-color:var(--blue)}
:focus-visible{outline:3px solid #649bea;outline-offset:2px}
svg{width:18px;height:18px;vertical-align:-4px;stroke:currentColor;fill:none;stroke-width:1.75;stroke-linecap:round;stroke-linejoin:round}
h1,h2,p{margin:0}
header,main{max-width:1580px;margin:auto}
header,.row,.actions{display:flex;align-items:center;gap:12px}
header,.row{justify-content:space-between}
header{height:74px;padding:0 clamp(20px,3vw,48px);border-bottom:1px solid var(--line)}
h1{font-size:19px;letter-spacing:-.4px}
h1 svg{color:var(--blue);width:25px;height:25px;vertical-align:-6px;margin-right:8px}
h1 span{font-weight:400;color:var(--muted)}
small,#progress,#count,.hint,#status{font-size:13px;color:var(--muted)}
main{display:grid;grid-template-columns:clamp(378px,34%,500px) 1fr;height:calc(100vh - 74px);height:calc(100dvh - 74px)}
aside,article{display:flex;flex-direction:column;min-width:0;min-height:0}
aside{padding:24px clamp(16px,2vw,32px);border-right:1px solid var(--line);gap:12px;background:#f8fafc}
#waves{display:flex;gap:5px}
#waves button{flex:1;background:none;border-color:transparent;padding:7px 4px;white-space:nowrap;font-size:14px;color:var(--muted)}
#waves button:first-child,#waves button:last-child{flex:2}
#waves button[aria-pressed=true]{color:white;background:#203d65}
#waves button:hover{border-color:#9bb2cb}
#search{width:100%;padding:11px 12px}
.filters{display:grid;grid-template-columns:1fr 1fr;gap:8px}
select{font-size:14px;width:100%;text-overflow:ellipsis}
#section{grid-column:span 2}
.link{border:0;background:transparent;color:var(--blue);padding:3px;font-size:14px}
#list{overflow:auto;min-height:0;scrollbar-width:thin;padding:3px;margin:-3px}
#list button{display:flex;align-items:baseline;gap:12px;width:100%;text-align:left;background:transparent;border:1px solid transparent;padding:13px 10px;line-height:1.42;font-size:14px;margin-bottom:3px}
#list button:hover{background:#edf1f7}
#list [aria-current=true]{border-color:#c5d6fa;background:#e8f0ff;color:#113f9c}
#list b,.kicker{color:var(--blue);font:650 13px ui-monospace,monospace}
#list small{display:block;color:var(--green);font-weight:500;margin-top:3px}
article{padding:clamp(20px,3vw,44px);gap:15px;overflow:auto}
.kicker{letter-spacing:.03em}
h2{max-width:40em;font-size:clamp(23px,2.1vw,34px);line-height:1.2;letter-spacing:-.65px;text-wrap:pretty}
#goal{color:var(--muted);max-width:78ch}
.actions{flex-wrap:wrap;gap:10px 20px}
#copy{white-space:nowrap;background:var(--blue);border:0;color:#fff;padding:11px 17px}
#copy:hover{background:#123a99}
#copy svg{margin-right:7px}
label{cursor:pointer;display:flex;align-items:center;gap:7px;font-size:14px}
input[type=checkbox]{width:18px;height:18px;accent-color:var(--blue);margin:0}
#report{font-size:14px;color:var(--green);font-weight:600}
#status{min-height:1.5em;margin-top:-5px;color:var(--green)}
#status.manual{color:#87450a}
.file{display:flex;align-items:center;flex-wrap:wrap;gap:4px 11px;color:var(--muted);font-size:13px}
code{font:14px ui-monospace,monospace;color:var(--ink);overflow-wrap:anywhere;user-select:all}
textarea{background:#f8fafc;border:1px solid var(--line);border-radius:10px;width:100%;padding:18px;resize:none;flex:1;min-height:210px;font:14px/1.65 ui-monospace,"DejaVu Sans Mono",monospace;overflow-wrap:anywhere;tab-size:2}
#empty{padding:25px}
[hidden]{display:none!important}
#back{display:none}
@media(max-width:850px),(max-height:620px){
header{height:auto;min-height:66px;flex-wrap:wrap;padding:16px 18px;gap:5px 15px}
main{display:block;height:auto}
aside{padding:16px 18px;border:0;border-bottom:1px solid var(--line)}
#list{max-height:min(34vh,300px)}
article{padding:21px 18px;overflow:visible}
#back{display:block;white-space:nowrap}
textarea{flex:auto;height:56vh;padding:14px;font-size:14px}
#search,select{font-size:16px}
}
@media(max-width:420px){h1{font-size:17px}#waves button{font-size:13px}.actions{gap:12px}.row{gap:6px}.filters select{padding-inline:6px}}
</style>
</head>
<body>
<header><h1><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 7l9-5 9 5-9 5zM3 12l9 5 9-5M3 17l9 5 9-5"/></svg>AgenTools <span> / Исследования</span></h1>
<p id="progress"></p></header>
<noscript>Для навигатора включите JavaScript или откройте INDEX.md.</noscript>
<main>
<aside aria-label="Каталог заданий">
<div id="waves" role="group" aria-label="Волна исследования"></div>
<input type="search" id="search" placeholder="Код, тема или вопрос" aria-label="Поиск по коду, теме или вопросу">
<div class="filters">
<select id="section" aria-label="Направление"><option value="">Все направления</option></select>
<select id="decision" aria-label="Решение"><option value="">Решение</option></select>
<select id="state" aria-label="Статус">
<option value="">Все статусы</option><option value="new">Без запуска</option>
<option value="started">Запущено</option><option value="pending">Ждём ответ</option><option value="ready">Есть отчёт</option>
</select>
</div>
<div class="row"><span id="count" aria-live="polite"></span><button class="link" id="clear">Сбросить</button></div>
<nav id="list" aria-label="Выберите задание"></nav>
<small id="storage">Отметки о запуске хранятся в этом браузере.</small>
</aside>
<p id="empty" hidden>Подходящих промптов нет. Сбросьте фильтры или найдите вопрос в <a href="synthesized/COVERAGE.md">карте всех проверок</a>. Часть вопросов проверяется локально.</p>
<article id="detail" aria-labelledby="title">
<div class="row"><p class="kicker" id="meta"></p><button class="link" id="back">К списку ↑</button></div>
<h2 id="title" tabindex="-1"></h2>
<p id="goal"></p>
<small id="questions"></small>
<div class="actions">
<button id="copy"><svg aria-hidden="true" viewBox="0 0 24 24"><rect x="8" y="8" width="13" height="13" rx="2"/><path d="M15 5V3H3v12h2"/></svg>Скопировать промпт</button>
<label><input type="checkbox" id="started">Запущено</label>
<span id="report"></span>
</div>
<p id="status" role="status"></p>
<p class="file">Пример имени <code id="filename"></code></p>
<textarea id="source" readonly spellcheck="false" aria-label="Полный Markdown задания"></textarea>
<p class="hint">Сохраните Word или Markdown в <code>outputs/</code>. Достаточно префикса Q с номером задания. Выполните <code>python3 desk.py</code> из папки research. Затем обновите страницу.</p>
</article>
</main>
<script type="application/json" id="data">__CATALOGUE__</script>
<script>
'use strict';
const el = id => document.getElementById(id);
const items = JSON.parse(el('data').textContent);
const key = 'edufy.agentools.research.started.v2';
let marked = new Set(), wave = '1', current;
function temporary() { el('storage').textContent = 'Хранилище недоступно. Отметки действуют до закрытия страницы.' }
try {
  const saved = JSON.parse(localStorage.getItem(key) || '[]');
  if (Array.isArray(saved)) marked = new Set(saved);
} catch { temporary() }
const values = field => [...new Set(items.map(item => item[field]))];
for (const value of values('section')) el('section').add(new Option(value, value));
for (const value of [...new Set(items.flatMap(item => item.decisions))].sort()) {
  el('decision').add(new Option(value, value));
}
for (const w of [...values('wave').sort(), '']) {
  const btn = document.createElement('button');
  btn.textContent = !w ? 'Все ' + items.length : ({1:'Старт', 2:'Текст', 3:'Профили'})[w];
  if (w) btn.setAttribute('aria-label', btn.textContent + ' · Волна ' + w);
  btn.dataset.wave = w;
  btn.onclick = () => { wave = w; render() };
  el('waves').append(btn);
}
const normalize = str => str.toLowerCase().replaceAll('ё', 'е');
const searchText = new Map(items.map(item => [item.code, normalize(
  [item.section, item.name, item.text.split('## Что вернуть')[0]
    .replace(/## Для чего нужна система.*?## Какие решения должен поддержать отчёт/s, '')].join(' ')
)]));
function matches(item, words) {
  if (wave && item.wave !== wave) return false;
  if (el('section').value && item.section !== el('section').value) return false;
  if (el('decision').value && !item.decisions.includes(el('decision').value)) return false;
  const done = marked.has(item.code);
  if (!({'':true, new:!done && !item.report, started:done, pending:done && !item.report, ready:item.report})[el('state').value]) return false;
  return words.every(word => {
    if (/^q\d\d$/.test(word)) return item.code === word.toUpperCase();
    if (/^d\d\d$/.test(word)) return item.decisions.includes(word.toUpperCase());
    if (/^[kmcrtvbe]0[1-8]$/.test(word)) return item.topics.includes(word.toUpperCase()) ||
      item.questions.includes('DF-' + word.toUpperCase() + '-');
    return searchText.get(item.code).includes(word);
  });
}
function select(item) {
  current = item;
  el('detail').hidden = !item;
  el('empty').hidden = !!item;
  if (!item) return;
  for (const btn of el('list').children) btn.setAttribute('aria-current', btn.dataset.code === item.code);
  el('meta').textContent = [item.code, item.section, 'Волна ' + item.wave].join(' · ');
  el('questions').textContent = item.decisions.join(', ') + '  ·  ' + item.questions + '  ·  Темы ' + item.topics.join(', ');
  el('title').textContent = item.title;
  el('goal').textContent = 'Результат — ' + item.goal + '.';
  el('filename').textContent = 'outputs/' + item.code + ' · ' + item.title + '.docx';
  el('source').value = item.text;
  el('source').scrollTop = 0;
  el('report').textContent = item.report ? '✓ Есть отчёт' : '';
  el('started').checked = marked.has(item.code);
  el('status').className = '';
  el('status').textContent = 'Копируется весь Markdown. Запуск отмечайте вручную.';
}
function render() {
  const words = normalize(el('search').value.trim()).split(/\s+/);
  const rows = items.filter(item => matches(item, words));
  for (const btn of el('waves').children) btn.setAttribute('aria-pressed', btn.dataset.wave === wave);
  el('progress').textContent = 'Запущено ' + items.filter(i => marked.has(i.code)).length + ' из ' + items.length +
    '   ·   С отчётом ' + items.filter(i => i.report).length;
  el('count').textContent = 'Задания · ' + rows.length + ' из ' + items.length;
  const offset = el('list').scrollTop;
  el('list').replaceChildren();
  for (const item of rows) {
    const btn = document.createElement('button'), code = document.createElement('b'), title = document.createElement('span');
    btn.dataset.code = code.textContent = item.code;
    title.textContent = item.title;
    if (item.report || marked.has(item.code)) {
      const note = document.createElement('small');
      note.textContent = item.report ? '✓ Есть отчёт' : 'Запущено';
      title.append(note);
    }
    btn.append(code,title);
    btn.onclick = () => {
      select(item);
      if (el('back').offsetWidth) {
        el('title').focus({preventScroll:true});
        el('detail').scrollIntoView();
      }
    };
    el('list').append(btn);
  }
  const keep = rows.includes(current);
  select(keep ? current : rows[0]);
  el('list').scrollTop = keep ? offset : 0;
}
el('started').onchange = () => {
  const prior = current, offset = el('source').scrollTop;
  if (el('started').checked) marked.add(current.code); else marked.delete(current.code);
  try { localStorage.setItem(key, JSON.stringify([...marked])) } catch { temporary() }
  render();
  if (prior === current) el('source').scrollTop = offset;
};
el('copy').onclick = async () => {
  const item = current;
  try {
    await navigator.clipboard.writeText(item.text);
  } catch {
    if (item !== current) return;
    const source = el('source');
    source.focus({preventScroll:true});
    source.select();
    let copied = false;
    try { copied = document.execCommand('copy') } catch {}
    if (!copied) {
      el('status').className = 'manual';
      el('status').textContent = 'Текст выделен. Нажмите Ctrl+C или ⌘C, на телефоне выберите «Копировать».';
      return;
    }
    el('copy').focus({preventScroll:true});
  }
  if (item === current) {
    el('status').className = '';
    el('status').textContent = item.code + ' · Весь промпт скопирован.';
  }
};
for (const id of ['search','section','decision','state']) el(id).oninput = () => {
  if (id !== 'state' && el(id).value.trim()) wave = '';
  render();
};
el('clear').onclick = () => {
  for (const id of ['search','section','decision','state']) el(id).value = '';
  wave = '';
  render();
};
el('back').onclick = () => {
  el('search').scrollIntoView({block:'center'});
  el('list').querySelector('[aria-current=true]').focus({preventScroll:true});
};
render();
</script>
</body>
</html>
'''


if __name__ == "__main__":
    rows = catalogue(ROOT)
    data = json.dumps(rows, ensure_ascii=False, separators=(",", ":")).replace("<", r"\u003c")
    (ROOT / "desk.html").write_bytes(PAGE.replace("__CATALOGUE__", data).encode("utf-8"))
    print(f"desk.html — {len(rows)} заданий, с отчётами {sum(row['report'] for row in rows)}")
