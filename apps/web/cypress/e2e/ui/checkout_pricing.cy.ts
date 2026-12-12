const mockCalculation = {
  plan_id: 1,
  plan_name: 'Test Premium',
  original_price: 299,
  plan_discount_amount: 0,
  price_after_plan_discount: 299,
  coupon_discount_amount: 0,
  subtotal: 299,
  total_tax: 0,
  taxes: [],
  total_amount: 299,
  currency: 'BDT',
};

function stubCheckoutApis(sslEnabled = true) {
  cy.intercept('POST', '**/v3/subscription/calculate-price*', {
    statusCode: 200,
    body: { status: true, data: mockCalculation },
  }).as('calculatePrice');
  cy.intercept('GET', '**/v3/payment-methods*', {
    statusCode: 200,
    body: {
      status: true,
      data: {
        sslcommerz: { enabled: sslEnabled, sandbox: true, currency: 'BDT' },
        default_gateway: 'sslcommerz',
        currency: 'BDT',
        country: 'BD',
        timezone: 'Asia/Dhaka',
      },
    },
  }).as('paymentMethods');
  cy.intercept('GET', '**/v3/app-configuration*', {
    statusCode: 200,
    body: { status: true, data: { currency: { currency_code: 'BDT', currency_symbol: '৳' } } },
  });
}

describe('Pricing and checkout (mocked UI)', () => {
  it('renders membership plans and follows a plan into checkout', () => {
    cy.visit('/pricing');
    cy.contains('h1', 'Choose Your Plan for Pure Islamic Entertainment').should('be.visible');
    cy.get('a[href^="/checkout/"]').filter(':visible').should('have.length.at.least', 1);
    cy.get('a[href^="/checkout/"]').filter(':visible').first().click();
    cy.location('pathname').should('match', /^\/checkout\//);
  });

  it('shows order total and SSLCOMMERZ as the sole payment gateway when enabled', () => {
    stubCheckoutApis(true);
    cy.visit('/checkout/1');
    cy.wait('@calculatePrice');
    cy.wait('@paymentMethods');
    cy.contains('h3', 'Order Summary').should('be.visible');
    cy.contains('Total Due Today').should('be.visible');
    cy.contains('Test Premium').should('be.visible');
    cy.getBySel('gateway-sslcommerz').should('be.visible').and('have.class', 'border-[#E5B869]');
    cy.contains('button', 'PayPal').should('not.exist');
    cy.contains('button', 'Stripe').should('not.exist');
    cy.getBySel('checkout-submit-btn').should('be.enabled').invoke('text').should('match', /Pay (Securely Now|with SSLCOMMERZ)/i);
  });

  it('blocks paid checkout and shows unavailable state when SSLCOMMERZ is disabled', () => {
    stubCheckoutApis(false);
    cy.visit('/checkout/1');
    cy.wait('@calculatePrice');
    cy.wait('@paymentMethods');
    cy.getBySel('payment-gateway-unavailable').should('be.visible');
    cy.getBySel('checkout-submit-btn').should('be.disabled');
  });

  it('shows an error for an invalid coupon and keeps the checkout usable', () => {
    cy.intercept('POST', '**/v3/subscription/calculate-price*', (request) => {
      const body = typeof request.body === 'string' ? (JSON.parse(request.body) as { coupon_code?: string }) : request.body;
      if (body?.coupon_code) {
        request.reply({ statusCode: 422, body: { message: 'Coupon code is invalid or expired.' } });
      } else {
        request.reply({ statusCode: 200, body: { status: true, data: mockCalculation } });
      }
    }).as('calculatePrice');
    cy.intercept('GET', '**/v3/payment-methods*', {
      statusCode: 200,
      body: { status: true, data: { sslcommerz: { enabled: true, sandbox: true, currency: 'BDT' } } },
    });
    cy.intercept('GET', '**/v3/app-configuration*', { statusCode: 200, body: { status: true, data: {} } });

    cy.visit('/checkout/1');
    cy.wait('@calculatePrice');
    cy.get('input[placeholder*="NOOR20"]').type('INVALID20');
    cy.contains('button', 'Apply').click();
    cy.wait('@calculatePrice');
    cy.contains('Coupon code is invalid or expired.').should('be.visible');
    cy.getBySel('checkout-submit-btn').should('be.enabled');
  });

  it('requires authentication before a guest can continue to payment', () => {
    stubCheckoutApis(true);
    cy.visit('/checkout/1');
    cy.wait('@paymentMethods');
    cy.getBySel('checkout-submit-btn').click();
    cy.location('pathname').should('eq', '/login');
    cy.location('search').should('eq', '?redirect=/checkout/1');
  });

  it('verifies entitlement on payment-success instead of trusting URL flags blindly', () => {
    cy.intercept('GET', '**/v3/user/subscription*', {
      statusCode: 200,
      body: { status: true, data: { has_active_subscription: false } },
    }).as('unverifiedSub');

    cy.visit('/payment-success?free=1');
    cy.wait('@unverifiedSub');
    cy.getBySel('payment-error').should('be.visible');
    cy.getBySel('payment-confirmed').should('not.exist');
  });

  it('confirms PPV rental separately from VIP subscription on payment-success', () => {
    cy.intercept('GET', '**/v3/payments/sslcommerz/status/TXN-PPV-1*', {
      statusCode: 200,
      body: {
        status: true,
        data: {
          tran_id: 'TXN-PPV-1',
          purchase_type: 'ppv',
          purchase_id: 42,
          amount_minor: 9900,
          currency: 'BDT',
          fulfilled: true,
          status: 'paid',
        },
      },
    }).as('ppvStatus');
    cy.intercept('GET', '**/v3/user/subscription*', { statusCode: 200, body: { status: true, data: { has_active_subscription: false } } });
    cy.intercept('GET', '**/v3/profile-details*', { statusCode: 200, body: { status: true, data: { id: 1, name: 'Test' } } });

    cy.visit('/payment-success?gateway=sslcommerz&tran_id=TXN-PPV-1');
    cy.wait('@ppvStatus');
    cy.getBySel('payment-confirmed').should('have.attr', 'data-confirmation-kind', 'ppv');
    cy.contains('Rental Purchase Confirmed!').should('be.visible');
    cy.contains('VIP Member Activated').should('not.exist');
  });
});
