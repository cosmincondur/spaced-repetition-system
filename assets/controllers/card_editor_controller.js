import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['text', 'insert'];

    connect() {
        this.insertTarget.hidden = false;
    }

    insert() {
        const field = this.textTarget;
        const position = field.selectionEnd;
        const prefix = position > 0 ? '\n\n' : '';
        const example = '```diagram\nRequest --> Controller\nController -->> Response\nService ..|> Interface\nService --- Repository\n```';
        const suffix = position < field.value.length ? '\n\n' : '\n';
        field.setRangeText(prefix + example + suffix, position, position, 'end');
        field.focus();
    }
}
