import { ACCEPTANCE_FIXTURES } from '../../fixtures/acceptance';

describe('Full-stack: Playback Authorization, Controls & Live TV', () => {
  it('authorizes and loads playback page for a free movie', () => {
    cy.loginRealCustomer(Cypress.expose('churnedEmail') as string);
    cy.visit(`/watch/movie/${ACCEPTANCE_FIXTURES.movies.free.id}`);
    cy.contains('h1', ACCEPTANCE_FIXTURES.movies.free.title, { timeout: 15000 }).should('be.visible');
  });

  it('authorizes paid movie playback for an active paid subscriber and advances media playback', () => {
    cy.loginRealCustomer(Cypress.expose('subscriberEmail') as string);
    cy.visit(`/watch/movie/${ACCEPTANCE_FIXTURES.movies.paid.id}`);
    cy.contains('h1', ACCEPTANCE_FIXTURES.movies.paid.title, { timeout: 15000 }).should('be.visible');
    cy.get('video', { timeout: 15000 })
      .should('exist')
      .then(($video) => {
        const video = $video[0] as HTMLVideoElement;
        video.muted = true;
        return video.play().catch(() => undefined);
      });
    cy.get('video').should(($video) => {
      const video = $video[0] as HTMLVideoElement;
      expect(video.readyState).to.be.greaterThan(0);
      expect(video.currentTime).to.be.greaterThan(0);
    });
    cy.get('video').then(($video) => {
      const video = $video[0] as HTMLVideoElement;
      video.pause();
      expect(video.paused).to.eq(true);
      video.currentTime = 2;
      expect(video.currentTime).to.be.at.least(1.5);
    });
  });

  it('enforces subscription gate on paid movie for an expired/churned customer', () => {
    cy.loginRealCustomer(Cypress.expose('churnedEmail') as string);
    cy.visit(`/watch/movie/${ACCEPTANCE_FIXTURES.movies.paid.id}`);
    cy.contains('h1', ACCEPTANCE_FIXTURES.movies.paid.title, { timeout: 15000 }).should('be.visible');
    cy.contains(/subscribe|upgrade|vip|membership|unlock|plan/i, { timeout: 15000 }).should('be.visible');
  });

  it('lists seeded Live TV channels on /live-tv and allows switching between channels', () => {
    cy.loginRealCustomer(Cypress.expose('subscriberEmail') as string);
    cy.visit('/live-tv');
    cy.contains(ACCEPTANCE_FIXTURES.liveTv.freeChannel.name, { timeout: 15000 }).should('be.visible');
    cy.contains(ACCEPTANCE_FIXTURES.liveTv.paidChannel.name).should('be.visible');

    // Switch channel
    cy.contains(ACCEPTANCE_FIXTURES.liveTv.paidChannel.name).click({ force: true });
    cy.contains(ACCEPTANCE_FIXTURES.liveTv.paidChannel.name).should('be.visible');
  });
});
