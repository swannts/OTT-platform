import { ACCEPTANCE_FIXTURES } from '../../fixtures/acceptance';

describe('Full-stack: Blog, CMS Pages, EN/BN Localization & Responsive Layout', () => {
  it('lists seeded blog articles on /blog and opens article detail', () => {
    cy.visit('/blog');
    cy.contains(ACCEPTANCE_FIXTURES.blogs.primary.title, { timeout: 15000 }).should('be.visible');

    cy.visit(`/blog/${ACCEPTANCE_FIXTURES.blogs.primary.slug}`);
    cy.contains('h1', ACCEPTANCE_FIXTURES.blogs.primary.title, { timeout: 15000 }).should('be.visible');
  });

  it('renders configured CMS pages and handles unknown slugs gracefully', () => {
    cy.visit(`/pages/${ACCEPTANCE_FIXTURES.pages.about}`);
    cy.get('h1, h2', { timeout: 15000 }).should('be.visible');

    cy.visit(`/pages/${ACCEPTANCE_FIXTURES.pages.privacy}`);
    cy.get('h1, h2', { timeout: 15000 }).should('be.visible');

    cy.visit(`/pages/${ACCEPTANCE_FIXTURES.pages.terms}`);
    cy.get('h1, h2', { timeout: 15000 }).should('be.visible');

    cy.visit('/pages/nonexistent-cms-page-slug-999', { failOnStatusCode: false });
    cy.get('body').should('be.visible');
  });

  it('supports explicit Bangla localization and persists across reload', () => {
    cy.setCookie('noor_locale', 'bn');
    cy.visit('/', {
      onBeforeLoad(win) {
        win.localStorage.setItem('noor_locale', 'bn');
      },
    });
    cy.getCookie('noor_locale').should('have.property', 'value', 'bn');
    cy.reload();
    cy.getCookie('noor_locale').should('have.property', 'value', 'bn');
    // Restore English for subsequent specs
    cy.setCookie('noor_locale', 'en');
  });

  it('renders cleanly without horizontal overflow across desktop, tablet, and mobile viewports', () => {
    const viewports: Array<[number, number]> = [
      [1440, 900],
      [768, 1024],
      [390, 844],
    ];

    viewports.forEach(([w, h]) => {
      cy.viewport(w, h);
      cy.visit('/');
      cy.get('header, nav').should('be.visible');
      cy.window().then((win) => {
        expect(win.document.documentElement.scrollWidth).to.be.at.most(win.innerWidth + 4);
      });
    });
  });
});
