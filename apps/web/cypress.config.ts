const config = {
  e2e: {
    baseUrl: process.env.CYPRESS_BASE_URL || 'http://127.0.0.1:3000',
    specPattern: 'cypress/e2e/**/*.cy.ts',
    viewportWidth: 1440,
    viewportHeight: 900,
    video: process.env.CYPRESS_VIDEO === 'true',
    screenshotOnRunFailure: true,
    defaultCommandTimeout: 12000,
    requestTimeout: 15000,
    responseTimeout: 20000,
    expose: {
      customerPassword: process.env.CYPRESS_CUSTOMER_PASSWORD || 'demopass',
      subscriberEmail: process.env.CYPRESS_SUBSCRIBER_EMAIL || 'demo.subscriber@example.test',
      familyEmail: process.env.CYPRESS_FAMILY_EMAIL || 'demo.family@example.test',
      trialActiveEmail: process.env.CYPRESS_TRIAL_ACTIVE_EMAIL || 'demo.trial.active@example.test',
      churnedEmail: process.env.CYPRESS_CHURNED_EMAIL || 'demo.churned@example.test',
      ppvEmail: process.env.CYPRESS_PPV_EMAIL || 'demo.ppv@example.test',
      bannedEmail: process.env.CYPRESS_BANNED_EMAIL || 'demo.banned@example.test',
      freeEmail: process.env.CYPRESS_FREE_EMAIL || 'demo.customer.0016@example.test',
      validCoupon: process.env.CYPRESS_VALID_COUPON || 'DEMO20',
    },
    setupNodeEvents(_on: unknown, cfg: unknown) {
      return cfg;
    },
  },
};

export default config;
