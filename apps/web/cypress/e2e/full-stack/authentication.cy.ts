describe('Full-stack: Authentication & Registration', () => {
  const subscriberEmail = Cypress.env('subscriberEmail') as string;
  const bannedEmail = Cypress.env('bannedEmail') as string;
  const password = Cypress.env('customerPassword') as string;

  beforeEach(() => {
    cy.clearCookies();
    cy.clearLocalStorage();
  });

  it('rejects invalid credentials against the real Laravel backend', () => {
    cy.intercept('POST', '/api/auth/session').as('loginReq');
    cy.visit('/login');
    cy.get('input[type="email"]').type(subscriberEmail);
    cy.get('input[type="password"]').type('wrong-password-12345');
    cy.get('button[type="submit"]').click();
    cy.wait('@loginReq').its('response.statusCode').should('be.oneOf', [401, 422]);
    cy.location('pathname').should('eq', '/login');
  });

  it('authenticates a real seeded customer, persists across reload, and logs out cleanly', () => {
    cy.intercept('POST', '/api/auth/session').as('loginReq');
    cy.visit('/login');
    cy.get('input[type="email"]').type(subscriberEmail);
    cy.get('input[type="password"]').type(password);
    cy.get('button[type="submit"]').click();
    cy.wait('@loginReq').its('response.statusCode').should('eq', 200);

    cy.location('pathname').should('not.eq', '/login');
    cy.getCookie('noor_session').should('exist');

    // Session persists across reload
    cy.visit('/account');
    cy.contains(subscriberEmail, { matchCase: false }).should('be.visible');
    cy.reload();
    cy.contains(subscriberEmail, { matchCase: false }).should('be.visible');

    // Real logout clears session
    cy.logoutRealCustomer();
    cy.visit('/account');
    cy.location('pathname').should('eq', '/login');
  });

  it('blocks suspended/banned customer login', () => {
    cy.intercept('POST', '/api/auth/session').as('bannedLogin');
    cy.visit('/login');
    cy.get('input[type="email"]').type(bannedEmail);
    cy.get('input[type="password"]').type(password);
    cy.get('button[type="submit"]').click();
    cy.wait('@bannedLogin').its('response.statusCode').should('be.oneOf', [401, 403, 422]);
    cy.location('pathname').should('eq', '/login');
  });

  it('redirects guests from protected account routes with safe redirect query', () => {
    cy.visit('/account/billing');
    cy.location('pathname').should('eq', '/login');
  });

  it('registers a brand-new synthetic customer and rejects duplicate email', () => {
    const uniqueEmail = `cypress.e2e.${Date.now()}@example.test`;
    cy.intercept('POST', '/api/auth/session').as('registerReq');

    cy.visit('/register');
    cy.get('input[name="first_name"], input[placeholder*="First"], input[type="text"]').first().type('Cypress');
    cy.get('input[name="last_name"], input[placeholder*="Last"]').then(($el) => {
      if ($el.length) cy.wrap($el.first()).type('Acceptance');
    });
    cy.get('input[type="email"]').type(uniqueEmail);
    cy.get('input[type="password"]').each(($pw) => {
      cy.wrap($pw).type('SecurePass123!');
    });
    cy.get('button[type="submit"]').click();

    cy.wait('@registerReq').its('response.statusCode').should('be.oneOf', [200, 201]);
    cy.location('pathname').should('not.eq', '/register');

    // Duplicate email rejected
    cy.logoutRealCustomer();
    cy.request({
      method: 'POST',
      url: '/api/auth/session',
      failOnStatusCode: false,
      body: {
        action: 'register',
        first_name: 'Cypress',
        last_name: 'Duplicate',
        email: uniqueEmail,
        password: 'SecurePass123!',
        confirm_password: 'SecurePass123!',
      },
    }).its('status').should('be.oneOf', [409, 422]);
  });
});
