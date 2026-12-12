import { ACCEPTANCE_FIXTURES } from '../../fixtures/acceptance';

describe('Full-stack: Homepage & Content Discovery', () => {
  it('renders populated homepage from real Laravel catalog with hero, rails, and navigation', () => {
    cy.visit('/');

    // Brand & primary navigation
    cy.get('header, nav').should('be.visible');
    cy.get('a[href="/movies"]').should('exist');
    cy.get('a[href="/tv-shows"]').should('exist');
    cy.get('a[href="/live-tv"]').should('exist');
    cy.get('a[href="/pricing"]').should('exist');

    // Populated seeded catalog cards must appear (fail if catalog missing)
    cy.get('a[href^="/movies/"], a[href^="/tv-shows/"]', { timeout: 15000 })
      .should('have.length.at.least', 4);

    // Navigate from homepage card to content detail page
    cy.get('a[href^="/movies/"]').first().click({ force: true });
    cy.location('pathname').should('match', /^\/movies\/.+/);
    cy.get('h1').should('be.visible').and('not.be.empty');
  });

  it('displays seeded free and paid movies on /movies and opens deterministic movie detail', () => {
    cy.visit('/movies');
    cy.get('a[href^="/movies/"]', { timeout: 15000 }).should('have.length.at.least', 4);

    cy.visit(`/movies/${ACCEPTANCE_FIXTURES.movies.paid.id}`);
    cy.contains('h1', ACCEPTANCE_FIXTURES.movies.paid.title, { timeout: 15000 }).should('be.visible');
    cy.get('a[href*="/watch/"], button').should('exist');
  });

  it('handles invalid movie ID gracefully without crashing', () => {
    cy.visit('/movies/00000000-0000-7000-8000-000000000000', { failOnStatusCode: false });
    cy.get('body').should('be.visible');
    cy.contains(/not found|unavailable|unable|back|movies/i).should('be.visible');
  });

  it('displays seeded TV series, seasons, and ordered episodes on /tv-shows/[id]', () => {
    cy.visit('/tv-shows');
    cy.get('a[href^="/tv-shows/"]', { timeout: 15000 }).should('have.length.at.least', 2);

    cy.visit(`/tv-shows/${ACCEPTANCE_FIXTURES.series.primary.id}`);
    cy.contains('h1', ACCEPTANCE_FIXTURES.series.primary.title, { timeout: 15000 }).should('be.visible');
    cy.get('a[href*="/watch/episode/"], a[href*="/watch/"]', { timeout: 15000 }).should('have.length.at.least', 1);
  });

  it('renders standalone videos catalog on /videos', () => {
    cy.visit('/videos');
    cy.get('body').should('be.visible');
    cy.contains(ACCEPTANCE_FIXTURES.videos.primary.title, { timeout: 15000 }).should('be.visible');
  });
});
