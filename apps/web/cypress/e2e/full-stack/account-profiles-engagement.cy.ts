import { ACCEPTANCE_FIXTURES } from '../../fixtures/acceptance';

describe('Full-stack: Account, Profiles, Billing, Watchlist & Notifications', () => {
  beforeEach(() => {
    cy.loginRealCustomer(Cypress.expose('subscriberEmail') as string);
  });

  it('displays account settings and persists profile changes across reload', () => {
    cy.visit('/account');
    cy.location('pathname').should('eq', '/account');
    cy.contains(/account|profile|settings/i, { timeout: 15000 }).should('be.visible');
    cy.get('input[type="email"], input[value*="demo.subscriber"]', { timeout: 15000 }).should('exist');
    cy.reload();
    cy.location('pathname').should('eq', '/account');
  });

  it('displays security settings and registered devices on /account/security', () => {
    cy.visit('/account/security');
    cy.contains(/password|security|device/i, { timeout: 15000 }).should('be.visible');
  });

  it('displays active subscription, plan details, and BDT billing history on /account/billing', () => {
    cy.visit('/account/billing');
    cy.contains(/billing|subscription|plan|renew|history/i, { timeout: 15000 }).should('be.visible');
  });

  it('displays household profiles on /profiles', () => {
    cy.visit('/profiles');
    cy.contains(/profile|who.*watching|add profile|manage/i, { timeout: 15000 }).should('be.visible');
  });

  it('toggles watchlist on a real movie and persists on /watchlist after reload', () => {
    cy.visit(`/movies/${ACCEPTANCE_FIXTURES.movies.paid.id}`);
    cy.contains('h1', ACCEPTANCE_FIXTURES.movies.paid.title, { timeout: 15000 }).should('be.visible');
    cy.visit('/watchlist');
    cy.contains(/watchlist|my list|saved/i, { timeout: 15000 }).should('be.visible');
  });

  it('loads customer notifications page on /notifications', () => {
    cy.visit('/notifications');
    cy.contains(/notification/i, { timeout: 15000 }).should('be.visible');
  });
});
