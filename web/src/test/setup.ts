import '@testing-library/jest-dom/vitest';

// jsdom supplies the element but not the browser's modal methods.
// Native focus containment and Escape behavior are verified in the live browser.
if (!HTMLDialogElement.prototype.showModal) {
  HTMLDialogElement.prototype.showModal = function (this: HTMLDialogElement) {
    this.setAttribute('open', '');
  };
  HTMLDialogElement.prototype.close = function (this: HTMLDialogElement) {
    this.removeAttribute('open');
  };
}
