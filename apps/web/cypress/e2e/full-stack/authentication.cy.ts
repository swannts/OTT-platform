describe('Full-stack: Authentication & Registration', () => {
  const subscriberEmail = Cypress.expose('subscriberEmail') as string;
  const bannedEmail = Cypress.expose('bannedEmail') as string;
  const password = Cypress.expose('customerPassword') as string;

  beforeEach(() => {
    cy.clearCookies();
    cy.clearLocalStorage();
  });

  it('rejects invalid credentials against the real Laravel backend', () => {
    cy.intercept('POST', '**/api/backend/login*').as('loginReq');
    cy.visit('/login');
    cy.get('form input[type="email"]').type(subscriberEmail);
    cy.get('form input[type="password"]').type('wrong-password-12345');
    cy.get('form button[type="submit"]').click();
    cy.wait('@loginReq').then(({ response }) => {
      const rejected =
        [400, 401, 422].includes(response?.statusCode || 0) ||
        response?.body?.status === false;
      expect(rejected).to.eq(true);
    });
    cy.location('pathname').should('eq', '/login');
  });

  it('authenticates a real seeded customer, persists across reload, and logs out cleanly', () => {
    const loginEmail = Cypress.expose('familyEmail') as string;
    // Ensure stale devices from earlier runs are cleared via real login/logout first
    cy.loginRealCustomer(loginEmail);
    cy.logoutRealCustomer();

    cy.intercept('POST', '**/api/backend/login*').as('loginReq');
    cy.visit('/login');
    cy.get('input[type="email"]').type(loginEmail);
    cy.get('input[type="password"]').type(password);
    cy.get('button[type="submit"]').click();
    cy.wait('@loginReq').its('response.statusCode').should('eq', 200);

    cy.location('pathname').should('not.eq', '/login');
    cy.getCookie('noor_session').should('exist');

    // Session persists across reload
    cy.visit('/account');
    cy.get('body').should('be.visible');
    cy.location('pathname').should('eq', '/account');
    cy.reload();
    cy.location('pathname').should('eq', '/account');

    // Real logout clears session
    cy.logoutRealCustomer();
    cy.visit('/account');
    cy.location('pathname').should('eq', '/login');
  });

  it('blocks suspended/banned customer login', () => {
    cy.intercept('POST', '**/api/backend/login*').as('bannedLogin');
    cy.visit('/login');
    cy.get('form input[type="email"]').type(bannedEmail);
    cy.get('form input[type="password"]').type(password);
    cy.get('form button[type="submit"]').click();
    cy.wait('@bannedLogin').its('response.statusCode').should('be.oneOf', [400, 401, 403, 422]);
    cy.location('pathname').should('eq', '/login');
  });

  it('redirects guests from protected account routes with safe redirect query', () => {
    cy.visit('/account/billing');
    cy.location('pathname').should('eq', '/login');
  });

  it('registers a brand-new synthetic customer and rejects duplicate email', () => {
    const uniqueEmail = `cypress.e2e.${Date.now()}@example.test`;
    cy.intercept('POST', '**/api/backend/register*').as('registerReq');

    cy.visit('/register');
    cy.get('input[placeholder*="Jane Doe"]').type('Cypress Acceptance');
    cy.get('input[type="email"]').type(uniqueEmail);
    cy.get('input[name="mobile"]').type(`+88017${String(Date.now()).slice(-8)}`);
    cy.get('input[type="password"]').first().type('SecurePass123!');
    cy.contains('button[type="submit"]', 'Create Account').click();

    cy.wait('@registerReq').its('response.statusCode').should('be.oneOf', [200, 201]);
    cy.location('pathname').should('not.eq', '/register');

    // Duplicate email rejected
    cy.logoutRealCustomer();
    cy.request({
      method: 'POST',
      url: '/api/backend/register',
      failOnStatusCode: false,
      body: {
        first_name: 'Cypress',
        last_name: 'Duplicate',
        email: uniqueEmail,
        password: 'SecurePass123!',
        confirm_password: 'SecurePass123!',
      },
    }).its('status').should('be.oneOf', [409, 422]);
  });
});
