import Component from 'ShopUi/models/component';

export default class {{CLASS}} extends Component {
    protected init(): void {
        this.querySelector(`.${this.jsName}__trigger`).addEventListener('click', () =>
            this.classList.toggle(`${this.name}--active`),
        );
    }
}
