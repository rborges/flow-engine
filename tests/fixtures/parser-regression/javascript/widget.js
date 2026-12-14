import { renderWidget } from './render';

export function bootWidget() {
    renderWidget();
}

export const refreshWidget = () => {
    return fetch('/api/widget');
};

