/**
 * Помощник по итогам встречи: ввод, запрос к API, рендер, история, экспорт.
 */

(() => {
  'use strict';

  const API = {
    summary: 'api/summary',
    history: 'api/history',
    export:  'api/export',
  };

  const el = {
    form:        document.getElementById('summarize-form'),
    title:       document.getElementById('meeting-title'),
    transcript:  document.getElementById('transcript'),
    charCount:   document.getElementById('char-count'),
    lengthWarn:  document.getElementById('length-warning'),
    submit:      document.getElementById('submit-btn'),
    formError:   document.getElementById('form-error'),

    historyList:  document.getElementById('history-list'),
    historyTotal: document.getElementById('history-total'),
    historyEmpty: document.getElementById('history-empty'),
    filters:      document.getElementById('history-filters'),
    filterQ:      document.getElementById('filter-q'),
    filterFrom:   document.getElementById('filter-date-from'),
    filterTo:     document.getElementById('filter-date-to'),
    filtersReset: document.getElementById('filters-reset'),

    resultTitle:   document.getElementById('result-title'),
    resultMeta:    document.getElementById('result-meta'),
    resultBody:    document.getElementById('result-body'),
    resultLoading: document.getElementById('result-loading'),
    resultActions: document.getElementById('result-actions'),
    exportMd:      document.getElementById('export-md'),
    exportCsv:     document.getElementById('export-csv'),
    copyMd:        document.getElementById('copy-md'),
    deleteMeeting: document.getElementById('delete-meeting'),
  };

  const WARN_CHARS = 40000;
  const MAX_CHARS  = 200000;

  /** Текущая открытая встреча, null — если показан свежий результат. */
  let activeId = null;
  /** Последний отрендеренный результат в Markdown, для кнопки «Копировать». */
  let lastMarkdown = '';

  // ---------- Счётчик символов ----------

  function updateCounter() {
    const length = el.transcript.value.length;
    el.charCount.textContent = length.toLocaleString('ru-RU') + ' символов';

    if (length > MAX_CHARS) {
      el.lengthWarn.textContent = 'Слишком длинно, сервер отклонит запрос';
      el.lengthWarn.hidden = false;
    } else if (length > WARN_CHARS) {
      el.lengthWarn.textContent = 'Очень длинный текст, анализ может занять больше времени';
      el.lengthWarn.hidden = false;
    } else {
      el.lengthWarn.hidden = true;
    }
  }

  el.transcript.addEventListener('input', updateCounter);

  // ---------- Состояния панели результата ----------

  function setLoading(isLoading) {
    el.submit.disabled = isLoading;
    el.submit.textContent = isLoading ? 'Анализирую...' : 'Собрать итоги';
    el.resultLoading.hidden = !isLoading;

    if (isLoading) {
      el.resultBody.hidden = true;
      el.resultActions.hidden = true;
      el.resultMeta.hidden = true;
    }
  }

  function showError(message) {
    el.formError.textContent = message;
    el.formError.hidden = false;
  }

  function clearError() {
    el.formError.hidden = true;
    el.formError.textContent = '';
  }

  // ---------- Отправка на анализ ----------

  el.form.addEventListener('submit', async (event) => {
    event.preventDefault();
    clearError();

    const transcript = el.transcript.value.trim();

    if (transcript.length < 40) {
      showError('Вставьте расшифровку встречи — слишком мало текста для анализа.');
      return;
    }

    if (transcript.length > MAX_CHARS) {
      showError('Текст слишком длинный. Разбейте встречу на части.');
      return;
    }

    setLoading(true);

    try {
      const response = await fetch(API.summary, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          transcript,
          title: el.title.value.trim(),
        }),
      });

      const data = await readJson(response);

      if (!response.ok) {
        throw new Error(data.error || 'Не удалось получить итоги');
      }

      lastMarkdown = toMarkdown(data);
      activeId = data.id;
      renderResult(data);
      el.transcript.value = '';
      el.title.value = '';
      updateCounter();
      await loadHistory();
      highlightActive();
    } catch (error) {
      showError(error.message === 'Failed to fetch'
        ? 'Сервер недоступен. Проверьте, что PHP-сервер запущен.'
        : error.message);
      el.resultBody.hidden = false;
    } finally {
      setLoading(false);
    }
  });

  /** Прочитать JSON, не падая на пустом ответе. */
  async function readJson(response) {
    const text = await response.text();
    if (!text) return {};

    try {
      return JSON.parse(text);
    } catch {
      return { error: 'Сервер вернул некорректный ответ' };
    }
  }

  // ---------- Рендер результата ----------

  function renderResult(meeting) {
    el.resultTitle.textContent = meeting.title || 'Результат';

    el.resultMeta.textContent = [
      formatDate(meeting.created_at),
      meeting.task_count !== undefined
        ? `задач: ${meeting.task_count}`
        : `задач: ${(meeting.tasks || []).length}`,
      meeting.model ? `модель: ${shortModel(meeting.model)}` : null,
    ].filter(Boolean).join(' · ');
    el.resultMeta.hidden = false;

    el.resultBody.innerHTML = '';
    el.resultBody.hidden = false;

    const summary = section('Резюме');
    summary.appendChild(paragraph(meeting.summary || 'Резюме не сформировано.'));
    el.resultBody.appendChild(summary);

    if ((meeting.decisions || []).length > 0) {
      const block = section('Решения');
      block.appendChild(list(meeting.decisions.map(String)));
      el.resultBody.appendChild(block);
    }

    const tasksBlock = section('Задачи');
    tasksBlock.appendChild(renderTasks(meeting.tasks || []));
    el.resultBody.appendChild(tasksBlock);

    el.exportMd.href = exportUrl(meeting.id, 'md');
    el.exportCsv.href = exportUrl(meeting.id, 'csv');
    el.resultActions.hidden = false;
  }

  function section(titleText) {
    const wrapper = document.createElement('div');
    wrapper.className = 'section';

    const heading = document.createElement('h3');
    heading.className = 'section__title';
    heading.textContent = titleText;

    wrapper.appendChild(heading);
    return wrapper;
  }

  function paragraph(text) {
    const p = document.createElement('p');
    p.textContent = text;
    return p;
  }

  function list(items) {
    const ul = document.createElement('ul');
    ul.className = 'list';

    for (const item of items) {
      const li = document.createElement('li');
      li.textContent = item;
      ul.appendChild(li);
    }

    return ul;
  }

  function renderTasks(tasks) {
    if (tasks.length === 0) {
      return paragraph('Задачи не выявлены.');
    }

    const wrap = document.createElement('div');
    wrap.className = 'tasks__wrap';

    const table = document.createElement('table');
    table.className = 'tasks';

    table.appendChild(tableHead(['Задача', 'Исполнитель', 'Срок', 'Приоритет']));

    const tbody = document.createElement('tbody');

    for (const task of tasks) {
      const row = document.createElement('tr');
      row.appendChild(cell(task.title || '—'));
      row.appendChild(cell(dash(task.owner)));
      row.appendChild(cell(dash(task.due)));
      row.appendChild(priorityCell(task.priority));
      tbody.appendChild(row);
    }

    table.appendChild(tbody);
    wrap.appendChild(table);
    return wrap;
  }

  function tableHead(labels) {
    const thead = document.createElement('thead');
    const row = document.createElement('tr');

    for (const label of labels) {
      const th = document.createElement('th');
      th.textContent = label;
      th.scope = 'col';
      row.appendChild(th);
    }

    thead.appendChild(row);
    return thead;
  }

  function cell(text) {
    const td = document.createElement('td');
    td.textContent = text;
    return td;
  }

  function priorityCell(priority) {
    const key = String(priority || '').toLowerCase();
    const labels = { high: 'Высокий', medium: 'Средний', low: 'Низкий' };

    const td = document.createElement('td');
    const span = document.createElement('span');
    span.className = 'priority' + (labels[key] ? ' priority--' + key : '');
    span.textContent = labels[key] || '—';

    td.appendChild(span);
    return td;
  }

  function dash(value) {
    const text = String(value ?? '').trim();
    return text === '' || text.toLowerCase() === 'null' ? '—' : text;
  }

  // ---------- История ----------

  async function loadHistory() {
    const params = new URLSearchParams();

    const q = el.filterQ.value.trim();
    if (q) params.set('q', q);
    if (el.filterFrom.value) params.set('date_from', el.filterFrom.value);
    if (el.filterTo.value)   params.set('date_to', el.filterTo.value);

    try {
      const response = await fetch(API.history + '?' + params.toString());
      const data = await readJson(response);

      if (!response.ok) {
        throw new Error(data.error || 'Не удалось загрузить историю');
      }

      renderHistory(data.items || []);
      el.historyTotal.textContent = data.total
        ? data.total.toLocaleString('ru-RU')
        : '';
    } catch (error) {
      el.historyList.innerHTML = '';
      el.historyEmpty.textContent = error.message;
      el.historyEmpty.hidden = false;
    }
  }

  function renderHistory(items) {
    el.historyList.innerHTML = '';
    el.historyEmpty.hidden = items.length > 0;

    if (items.length === 0) {
      el.historyEmpty.textContent = 'Истории пока нет';
      return;
    }

    for (const item of items) {
      const li = document.createElement('li');

      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'history__item';
      button.dataset.id = String(item.id);
      button.addEventListener('click', () => openMeeting(item.id));

      const title = document.createElement('span');
      title.className = 'history__title';
      title.textContent = item.title || 'Без названия';

      const meta = document.createElement('span');
      meta.className = 'history__meta';
      meta.textContent = [
        formatDate(item.created_at),
        `задач: ${item.task_count ?? 0}`,
      ].join(' · ');

      button.append(title, meta);
      li.appendChild(button);
      el.historyList.appendChild(li);
    }

    highlightActive();
  }

  function highlightActive() {
    for (const button of el.historyList.querySelectorAll('.history__item')) {
      button.classList.toggle('is-active', button.dataset.id === String(activeId));
    }
  }

  /** Открыть сохранённую встречу из истории. */
  async function openMeeting(id) {
    clearError();
    activeId = id;
    highlightActive();
    setLoading(true);

    try {
      const response = await fetch(API.history + '?id=' + encodeURIComponent(id));
      const data = await readJson(response);

      if (!response.ok) {
        throw new Error(data.error || 'Встреча не найдена');
      }

      lastMarkdown = toMarkdown(data);
      renderResult(data);
    } catch (error) {
      showError(error.message);
      el.resultBody.hidden = false;
    } finally {
      setLoading(false);
    }
  }

  el.filters.addEventListener('submit', (event) => {
    event.preventDefault();
    loadHistory();
  });

  el.filtersReset.addEventListener('click', () => {
    el.filters.reset();
    loadHistory();
  });

  // Поиск с задержкой, чтобы не дёргать сервер на каждый символ
  let searchTimer = null;
  el.filterQ.addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(loadHistory, 350);
  });

  // ---------- Действия над результатом ----------

  el.copyMd.addEventListener('click', async () => {
    if (!lastMarkdown) return;

    try {
      await navigator.clipboard.writeText(lastMarkdown);
      flash(el.copyMd, 'Скопировано');
    } catch {
      flash(el.copyMd, 'Не скопировано');
    }
  });

  el.deleteMeeting.addEventListener('click', async () => {
    if (!activeId) return;

    if (!confirm('Удалить встречу из истории?')) return;

    try {
      const response = await fetch(
        API.history + '?id=' + encodeURIComponent(activeId),
        { method: 'DELETE' }
      );

      if (!response.ok) {
        const data = await readJson(response);
        throw new Error(data.error || 'Не удалось удалить');
      }

      activeId = null;
      lastMarkdown = '';
      resetResult();
      await loadHistory();
    } catch (error) {
      showError(error.message);
    }
  });

  function flash(button, text) {
    const original = button.textContent;
    button.textContent = text;
    setTimeout(() => { button.textContent = original; }, 1600);
  }

  function resetResult() {
    el.resultTitle.textContent = 'Результат';
    el.resultBody.innerHTML = '';
    el.resultBody.appendChild(paragraph(
      'Вставьте расшифровку и нажмите «Собрать итоги». Результат появится здесь и сохранится в истории.'
    ));
    el.resultBody.hidden = false;
    el.resultMeta.hidden = true;
    el.resultActions.hidden = true;
  }

  // ---------- Утилиты ----------

  function exportUrl(id, format) {
    return API.export + '?id=' + encodeURIComponent(id) + '&format=' + format;
  }

  function shortModel(model) {
    const last = String(model).split('/').pop() || model;
    return last.length > 40 ? last.slice(0, 40) + '…' : last;
  }

  function formatDate(value) {
    const date = new Date(String(value).replace(' ', 'T') + (String(value).endsWith('Z') ? '' : 'Z'));

    if (Number.isNaN(date.getTime())) return String(value);

    return date.toLocaleString('ru-RU', {
      day: '2-digit', month: '2-digit', year: 'numeric',
      hour: '2-digit', minute: '2-digit',
    });
  }

  /** Собрать результат в Markdown — для копирования в буфер. */
  function toMarkdown(meeting) {
    const lines = ['# ' + (meeting.title || 'Встреча'), ''];

    lines.push('## Резюме', '', meeting.summary || '—', '');

    lines.push('## Решения', '');
    if ((meeting.decisions || []).length === 0) {
      lines.push('—');
    } else {
      meeting.decisions.forEach((item, index) => lines.push(`${index + 1}. ${item}`));
    }
    lines.push('');

    lines.push('## Задачи', '');
    if ((meeting.tasks || []).length === 0) {
      lines.push('—');
    } else {
      lines.push('| Задача | Исполнитель | Срок | Приоритет |', '| --- | --- | --- | --- |');
      for (const task of meeting.tasks) {
        lines.push(
          `| ${task.title || '—'} | ${dash(task.owner)} | ${dash(task.due)} | ${dash(task.priority)} |`
        );
      }
    }

    return lines.join('\n') + '\n';
  }

  // ---------- Старт ----------

  updateCounter();
  loadHistory();
})();