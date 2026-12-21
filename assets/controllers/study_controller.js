import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['answer', 'grade', 'edit'];

    switchDeck(event) {
        event.target.form.requestSubmit();
    }

    reveal() {
        if (this.answerTarget.open) {
            this.gradeTargets[0].parentNode.scrollIntoView({block: 'nearest'});
        }
    }

    key(event) {
        if (!this.hasAnswerTarget || event.repeat || event.metaKey || event.ctrlKey || event.altKey ||
            event.target.closest('input, textarea, select, button, a')) return;
        if (event.code === 'Space') {
            event.preventDefault();
            this.answerTarget.open = true;
        } else if (event.key === 'e') {
            this.editTarget.click();
        } else if (this.answerTarget.open && /^[1-4]$/.test(event.key)) {
            this.gradeTargets[Number(event.key) - 1].click();
        }
    }
}
