// Import commands.ts using ES2015 syntax:
import './commands';

// Default to English for deterministic UI specs unless a test explicitly opts into another locale.
Cypress.on('window:before:load', (win) => {
  if (!win.localStorage.getItem('noor_locale')) {
    win.localStorage.setItem('noor_locale', 'en');
  }
});

beforeEach(() => {
  cy.getCookie('noor_locale').then((cookie) => {
    if (!cookie) {
      cy.setCookie('noor_locale', 'en');
    }
  });
});
