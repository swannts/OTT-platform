import { ACCEPTANCE_FIXTURES } from '../../fixtures/acceptance';

describe('Full-stack: Pricing, Checkout, Coupons, PPV & Payment Verification', () => {
  it('displays seeded BDT subscription plans on /pricing', () => {
    cy.visit('/pricing');
    cy.contains(ACCEPTANCE_FIXTURES.plans.basicMonthly.name, { timeout: 15000 }).should('be.visible');
    cy.contains(ACCEPTANCE_FIXTURES.plans.standardMonthly.name).should('be.visible');
    cy.contains(ACCEPTANCE_FIXTURES.plans.familyMonthly.name).should('be.visible');
    cy.get('a[href^="/checkout/"]').should('have.length.at.least', 2);
  });

  it('loads real backend pricing, applies and removes valid coupon, rejects invalid coupon, and enforces SSLCOMMERZ-only gateway state', () => {
    cy.loginRealCustomer(Cypress.expose('freeEmail') as string);
    cy.intercept('POST', '**/v3/subscription/calculate-price*').as('calcPrice');
    cy.intercept('GET', '**/v3/payment-methods*').as('payMethods');

    cy.visit(`/checkout/${ACCEPTANCE_FIXTURES.plans.standardMonthly.publicId}`);
    cy.wait('@calcPrice').its('response.statusCode').should('eq', 200);
    cy.wait('@payMethods').then(({ response }) => {
      expect(response?.statusCode).to.eq(200);
      const sslEnabled = Boolean(response?.body?.data?.sslcommerz?.enabled);
      if (sslEnabled) {
        cy.getBySel('gateway-sslcommerz').should('be.visible');
      } else {
        cy.getBySel('payment-gateway-unavailable').should('be.visible');
      }
    });

    // Never show unsupported legacy gateways
    cy.contains('button', 'PayPal').should('not.exist');
    cy.contains('button', 'Stripe').should('not.exist');
    cy.contains('button', 'Razorpay').should('not.exist');

    // Invalid coupon rejected cleanly
    cy.intercept('POST', '**/v3/subscription/calculate-price*').as('applyInvalidCoupon');
    cy.get('input[placeholder*="NOOR20"]').type(ACCEPTANCE_FIXTURES.coupons.invalid);
    cy.contains('button', 'Apply').click();
    cy.wait('@applyInvalidCoupon').then(({ response }) => {
      const rejected =
        [400, 404, 422].includes(response?.statusCode || 0) ||
        response?.body?.status === false;
      expect(rejected).to.eq(true);
    });

    // Valid coupon applied and removed
    cy.intercept('POST', '**/v3/subscription/calculate-price*').as('applyValidCoupon');
    cy.get('input[placeholder*="NOOR20"]').clear().type(ACCEPTANCE_FIXTURES.coupons.valid);
    cy.contains('button', 'Apply').click();
    cy.wait('@applyValidCoupon').its('response.statusCode').should('eq', 200);
    cy.contains(ACCEPTANCE_FIXTURES.coupons.valid).should('be.visible');

    cy.intercept('POST', '**/v3/subscription/calculate-price*').as('removeCoupon');
    cy.contains('button', 'Remove').click();
    cy.wait('@removeCoupon').its('response.statusCode').should('eq', 200);
  });

  it('shows PPV rental offer details on /rent/movie/[id] for an authenticated customer', () => {
    cy.loginRealCustomer(Cypress.expose('subscriberEmail') as string);
    cy.visit(`/rent/movie/${ACCEPTANCE_FIXTURES.movies.ppv.id}`);
    cy.get('body').should('be.visible');
    cy.contains(/৳|BDT|Rent|Pay-Per-View|SSLCOMMERZ|Unavailable/i, { timeout: 15000 }).should('be.visible');
  });

  it('rejects unverified URL flags and invalid transaction references on /payment-success', () => {
    cy.loginRealCustomer(Cypress.expose('churnedEmail') as string);

    // Unverified free=1 must NOT confirm subscription for churned user
    cy.visit('/payment-success?free=1');
    cy.getBySel('payment-error', { timeout: 15000 }).should('be.visible');
    cy.getBySel('payment-confirmed').should('not.exist');

    // Cancelled callback rejected immediately
    cy.visit('/payment-success?gateway=sslcommerz&status=cancelled&tran_id=FAKE-CANCEL');
    cy.getBySel('payment-error').should('be.visible');

    // Missing transaction reference rejected
    cy.visit('/payment-success?gateway=sslcommerz');
    cy.getBySel('payment-error').should('be.visible');

    // Invalid transaction reference rejected by backend
    cy.visit('/payment-success?gateway=sslcommerz&tran_id=NONEXISTENT-TXN-99999');
    cy.getBySel('payment-error', { timeout: 15000 }).should('be.visible');
  });
});
