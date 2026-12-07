import './{{NAME}}.scss';
import register from 'ShopUi/app/registry';

export default register('{{NAME}}', () => import(/* webpackMode: "lazy" */ './{{NAME}}'));
