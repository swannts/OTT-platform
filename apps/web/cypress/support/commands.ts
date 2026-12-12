// Cypress custom commands
/// <reference types="cypress" />

/* Cypress custom commands extend its global namespace by design. */
/* eslint-disable @typescript-eslint/no-namespace */
declare namespace Cypress {
  interface Chainable {
    getBySel(
      selector: string,
      options?: Partial<Cypress.Loggable & Cypress.Timeoutable & Cypress.Withinable & Cypress.Shadow>
    ): Chainable<JQuery<HTMLElement>>;
    /** Mocked login helper for isolated UI specs under cypress/e2e/ui/ ONLY. */
    loginAsUser(
      customUser?: Partial<{ id: number; name: string; email: string; avatar: string; first_name?: string; last_name?: string }>,
      path?: string
    ): Chainable<void>;
    logoutUser(): Chainable<void>;
    /** Real backend authentication helper for full-stack specs under cypress/e2e/full-stack/. */
    loginRealCustomer(email?: string, password?: string): Chainable<void>;
    logoutRealCustomer(): Chainable<void>;
  }
}

Cypress.Commands.add('getBySel', (selector, options) => {
  return cy.get(`[data-testid="${selector}"]`, options);
});

Cypress.Commands.add('loginAsUser', (customUser = {}, path = '/') => {
  const user = {
    id: 1,
    name: 'Test Viewer',
    email: 'viewer@noor.tv',
    first_name: 'Test',
    last_name: 'Viewer',
    avatar: 'https://images.unsplash.com/photo-1535713875002-d1d0cf377fde?w=100&auto=format&fit=crop&q=80',
    is_subscribe: 1,
    ...customUser,
  };

  cy.intercept('GET', '**/api/backend/v3/profile-details*', {
    statusCode: 200,
    body: { status: true, data: user },
  });

  cy.intercept('GET', '**/api/backend/v3/user/subscription*', {
    statusCode: 200,
    body: {
      status: true,
      data: { has_active_subscription: true, is_subscribe: 1, plan_name: 'Test Premium' },
    },
  });

  cy.intercept('GET', '**/api/backend/account-setting*', {
    statusCode: 200,
    body: {
      status: true,
      data: {
        user,
        your_device: { id: 1, device_id: '127.0.0.1', device_name: 'Chrome on Mac', platform: 'Mac' },
        other_device: [],
      },
    },
  });

  cy.intercept('GET', '**/api/backend/user-profile-list*', {
    statusCode: 200,
    body: {
      status: true,
      data: [{ id: 1, name: 'Test Viewer', is_child_profile: 0, is_active: 1 }],
    },
  });

  cy.intercept('GET', '**/api/backend/v3/user/billing-history*', {
    statusCode: 200,
    body: { status: true, data: { data: [], current_page: 1, last_page: 1 } },
  });

  cy.setCookie('noor_session', 'cypress-session-token', { httpOnly: true, sameSite: 'lax' });
  cy.visit(path, {
    onBeforeLoad(win) {
      win.localStorage.setItem('token', 'mock-valid-jwt-token');
      win.localStorage.setItem('user', JSON.stringify(user));
    },
  });
});

Cypress.Commands.add('logoutUser', () => {
  cy.clearCookies();
  cy.visit('/', {
    onBeforeLoad(win) {
      win.localStorage.removeItem('token');
      win.localStorage.removeItem('user');
    },
  });
});

Cypress.Commands.add('loginRealCustomer', (email?: string, password?: string) => {
  const resolvedEmail = email || (Cypress.expose('subscriberEmail') as string);
  const resolvedPassword = password || (Cypress.expose('customerPassword') as string);

  cy.session(
    ['real-customer', resolvedEmail],
    () => {
      cy.request({
        method: 'POST',
        url: '/api/backend/login',
        failOnStatusCode: false,
        body: {
          email: resolvedEmail,
          password: resolvedPassword,
          device_id: 'cypress-acceptance-browser',
          device_name: 'Cypress Chromium',
          platform: 'web',
        },
      }).then((res) => {
        if (res.status === 406 && res.body?.device_management_token) {
          cy.setCookie('noor_session', res.body.device_management_token as string, {
            httpOnly: true,
            sameSite: 'lax',
          });
          cy.request({
            method: 'GET',
            url: '/api/backend/logout-all',
            failOnStatusCode: false,
          }).then(() => {
            cy.clearCookie('noor_session');
            cy.request({
              method: 'POST',
              url: '/api/backend/login',
              body: {
                email: resolvedEmail,
                password: resolvedPassword,
                device_id: 'cypress-acceptance-browser',
                device_name: 'Cypress Chromium',
                platform: 'web',
              },
            }).then((retryRes) => {
              expect(retryRes.status).to.eq(200);
              expect(retryRes.body?.status).to.eq(true);
            });
          });
          return;
        }
        expect(res.status).to.eq(200);
        expect(res.body?.status).to.eq(true);
      });
    },
    {
      validate() {
        cy.request({
          method: 'GET',
          url: '/api/backend/v3/profile-details',
          failOnStatusCode: false,
        }).its('status').should('eq', 200);
      },
    }
  );
});

Cypress.Commands.add('logoutRealCustomer', () => {
  cy.request({
    method: 'GET',
    url: '/api/backend/logout',
    failOnStatusCode: false,
  });
  cy.request({
    method: 'DELETE',
    url: '/api/auth/session',
    failOnStatusCode: false,
  });
  cy.clearCookies();
});
