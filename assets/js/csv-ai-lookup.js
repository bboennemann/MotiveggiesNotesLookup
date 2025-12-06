(() => {
  const data = typeof CsvAiLookupData !== 'undefined' ? CsvAiLookupData : null;
  if (!data) return;

  const escapeHtml = (value) =>
    value
      ? String(value)
          .replace(/&/g, '&amp;')
          .replace(/</g, '&lt;')
          .replace(/>/g, '&gt;')
          .replace(/"/g, '&quot;')
          .replace(/'/g, '&#039;')
      : '';

  const createOverlay = (message) => {
    const overlay = document.createElement('div');
    overlay.className = 'csv-ai-lookup__overlay';
    overlay.setAttribute('aria-live', 'polite');
    overlay.innerHTML =
      '<div class="csv-ai-lookup__overlay-box">' +
      '<div class="csv-ai-lookup__icon" aria-hidden="true">🔍</div>' +
      '<div class="csv-ai-lookup__overlay-text">' + escapeHtml(message || '') + '</div>' +
      '</div>';
    document.body.appendChild(overlay);
    return overlay;
  };

  const showOverlay = (overlay, message) => {
    if (!overlay) return;
    const textNode = overlay.querySelector('.csv-ai-lookup__overlay-text');
    if (textNode) {
      textNode.textContent = message || '';
    }
    overlay.classList.add('is-active');
  };

  const hideOverlay = (overlay) => {
    if (overlay) overlay.classList.remove('is-active');
  };

  const scrollToContainer = (container) => {
    if (!container) return;
    const top = container.getBoundingClientRect().top + window.scrollY - 20;
    window.scrollTo({ top, behavior: 'smooth' });
  };

  const renderRecommendations = (container, recommendations) => {
    if (!Array.isArray(recommendations) || recommendations.length === 0) {
      container.innerHTML = '<p class="csv-ai-lookup__notice">' + escapeHtml(data.strings.error) + '</p>';
      return;
    }

    const items = recommendations
      .map((rec) => {
        const note = escapeHtml(rec.recommended_note || '');
        const reasoning = escapeHtml(rec.reasoning || '');
        const noteType = escapeHtml(rec.note_type || '');
        const accomplishment = escapeHtml(rec.recommended_accomplishment || '');
        const age = typeof rec.child_age === 'number' ? rec.child_age : '';

        return (
          '<div class="csv-ai-lookup__item">' +
          '<div class="csv-ai-lookup__note">“' + note + '”</div>' +
          '<div class="csv-ai-lookup__reason"><strong>Why:</strong> ' + reasoning + '</div>' +
          '<div class="csv-ai-lookup__meta">' +
          (noteType ? '<span class="csv-ai-lookup__tag">' + noteType + '</span>' : '') +
          (accomplishment ? '<span class="csv-ai-lookup__tag">' + accomplishment + '</span>' : '') +
          (age ? '<span class="csv-ai-lookup__tag">Age ' + escapeHtml(age) + '</span>' : '') +
          '</div>' +
          '</div>'
        );
      })
      .join('');

    container.innerHTML = items;
  };

  const handleSubmit = async (form, results, containerMessage) => {
    const promptField = form.querySelector('textarea[name="prompt"]');
    const prompt = promptField ? promptField.value.trim() : '';
    if (!prompt) {
      results.textContent = data.strings.missingPrompt;
      return;
    }

    const currentMessage = containerMessage || data.strings.searching || '';
    results.textContent = data.strings.thinking;
    showOverlay(window.__csvAiOverlay, currentMessage);

    const params = new URLSearchParams();
    params.append('action', 'csv_ai_lookup');
    params.append('prompt', prompt);
    params.append('page_id', data.pageId || '');
    params.append('nonce', data.nonce || '');

    try {
      const response = await fetch(data.ajaxUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: params.toString(),
      });

      const payload = await response.json();
      if (!payload.success) {
        const message = payload?.data?.message || data.strings.error;
        results.textContent = message;
        hideOverlay(window.__csvAiOverlay);
        return;
      }

      renderRecommendations(results, payload.data.recommendations);
      hideOverlay(window.__csvAiOverlay);
      scrollToContainer(results);
    } catch (error) {
      results.textContent = data.strings.error;
      hideOverlay(window.__csvAiOverlay);
    }
  };

  const init = () => {
    const container = document.querySelector('.csv-ai-lookup');
    if (!container) return;
    const form = container.querySelector('.csv-ai-lookup__form');
    const results = container.querySelector('.csv-ai-lookup__results');
    if (!form || !results) return;

    const containerMessage = container.dataset.searchMessage || data.strings.searching || '';
    if (!window.__csvAiOverlay) {
      window.__csvAiOverlay = createOverlay(containerMessage);
    }

    form.addEventListener('submit', (event) => {
      event.preventDefault();
      handleSubmit(form, results, containerMessage);
    });
  };

  document.addEventListener('DOMContentLoaded', init);
})();
