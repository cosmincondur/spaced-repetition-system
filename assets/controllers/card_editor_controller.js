import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['modes', 'editButton', 'previewButton', 'editor', 'source', 'result', 'status', 'drawing'];
    static values = { url: String };

    connect() {
        this.modesTarget.hidden = false;
    }

    disconnect() {
        this.previewRequest?.abort();
    }

    edit() {
        this.previewRequest?.abort();
        this.showPreview(false);
    }

    async preview() {
        this.previewRequest?.abort();
        const request = new AbortController();
        this.previewRequest = request;
        this.showPreview(true);
        this.drawingTarget.replaceChildren();
        this.statusTarget.textContent = 'Rendering diagram…';
        try {
            const response = await fetch(this.urlValue, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                body: new URLSearchParams({
                    _token: this.sourceTarget.form.elements.namedItem('_token').value,
                    source: this.sourceTarget.value,
                }),
                signal: request.signal,
            });
            if (response.status !== 200 && response.status !== 422) {
                throw new Error('Preview request failed');
            }
            const { html, message } = await response.json();
            if (!request.signal.aborted) {
                this.drawingTarget.innerHTML = html;
                this.statusTarget.textContent = message;
            }
        } catch {
            if (!request.signal.aborted) {
                this.statusTarget.textContent = 'Preview unavailable. Try again.';
            }
        }
    }

    showPreview(visible) {
        this.editorTarget.hidden = visible;
        this.resultTarget.hidden = !visible;
        this.editButtonTarget.setAttribute('aria-pressed', String(!visible));
        this.previewButtonTarget.setAttribute('aria-pressed', String(visible));
    }
}
