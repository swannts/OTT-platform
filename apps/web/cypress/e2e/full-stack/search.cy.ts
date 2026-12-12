import { ACCEPTANCE_FIXTURES } from '../../fixtures/acceptance';

describe('Full-stack: Search (English & Bangla)', () => {
  it('returns relevant seeded movie results for an English query on /search?q=', () => {
    cy.visit('/search?q=Cordoba');
    cy.get('a[href^="/movies/"]', { timeout: 15000 }).should('have.length.at.least', 1);
    cy.contains('Light of Cordoba').should('be.visible');

    // Navigate to result
    cy.contains('a', 'Light of Cordoba').first().click({ force: true });
    cy.location('pathname').should('match', /^\/movies\/.+/);
  });

  it('returns relevant seeded series results for Seerah Chronicles', () => {
    cy.visit('/search?q=Seerah');
    cy.contains(ACCEPTANCE_FIXTURES.series.primary.title, { timeout: 15000 }).should('be.visible');
  });

  it('shows a clean empty-result state for a nonsense query', () => {
    cy.visit('/search?q=zzzxxyyynonexistent999888');
    cy.get('a[href^="/movies/"]').should('have.length', 0);
    cy.contains(/no results|nothing found|not found|try/i, { timeout: 15000 }).should('be.visible');
  });
});
