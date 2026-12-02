const marketingBaseRoutes = {
  'GET /api/admin/marketing/dashboard': { data: {} },
  'GET /api/admin/marketing/campaigns': { data: [] },
  'GET /api/admin/marketing/segments': { data: {} },
  'GET /api/admin/marketing/banners/content-types': { data: { content_types: [] } },
};

describe('admin catalog and homepage workflows', () => {
  it('creates and deletes a video catalog draft', () => {
    let videos = [];
    let createdPayload;

    cy.visitAdmin('/dashboard/videos', {
      permissions: [
        'admin.access',
        'content.view',
        'content.create',
        'content.update',
        'content.delete',
        'content.submit',
      ],
      routes: {
        'GET /api/admin/videos': () => ({
          data: videos,
          plans: [],
          meta: { current_page: 1, last_page: 1, per_page: 25, total: videos.length },
        }),
        'POST /api/admin/videos': (request) => {
          createdPayload = request.body;
          const video = {
            id: 501,
            status: 'draft',
            review_status: 'not_submitted',
            ...request.body,
          };
          videos = [video];
          request.reply({ statusCode: 201, body: { data: video } });
        },
        'DELETE /api/admin/videos/501': (request) => {
          videos = [];
          request.reply({ statusCode: 200, body: { message: 'Video draft deleted.' } });
        },
      },
    });

    cy.contains('h4', 'Video catalog').should('be.visible');
    cy.contains('button', 'New video').click();
    cy.get('[role="dialog"]').should('be.visible');
    cy.fillMuiField('Title', 'A Map of Shared Knowledge');
    cy.fillMuiField('Title in Bangla', 'জ্ঞানের মানচিত্র');
    cy.get('[role="dialog"]').contains('button', 'Create draft').click();

    cy.contains(
      'Video draft created. Add its artwork and media asset, then submit it for review.'
    ).should('be.visible');
    cy.contains('A Map of Shared Knowledge').should('be.visible');
    cy.then(() => {
      expect(createdPayload).to.include({
        name: 'A Map of Shared Knowledge',
        name_bn: 'জ্ঞানের মানচিত্র',
        access: 'free',
      });
    });

    cy.contains('tr', 'A Map of Shared Knowledge').contains('button', 'Delete').click();
    cy.get('[role="dialog"]').contains('button', 'Delete draft').click();
    cy.get('table[aria-label="Video catalog"] tbody').should(
      'not.contain.text',
      'A Map of Shared Knowledge'
    );
    cy.contains('No videos found').should('be.visible');
  });

  it('saves homepage ordering and bilingual section headings', () => {
    const homepage = {
      sections: [
        {
          key: 'latest-movies',
          title: 'Trending Now',
          title_bn: 'এখন ট্রেন্ডিং',
          enabled: true,
          content_ids: [8],
        },
        { key: 'live-now', title: 'Live Now', title_bn: 'লাইভ', enabled: true, content_ids: null },
      ],
      premium_card: {
        enabled: true,
        title: 'Go Premium',
        description: 'Watch more.',
        image_url: '',
        cta: 'Upgrade Now',
        url: '/pricing',
      },
      latest_movies: [{ id: 8, name: 'Demo: Lessons in Kindness' }],
    };
    let savedHomepage;

    cy.visitAdmin('/dashboard/marketing', {
      permissions: ['admin.access', 'marketing.campaigns.manage', 'marketing.banners.manage'],
      routes: {
        ...marketingBaseRoutes,
        'GET /api/admin/marketing/banners': { data: [] },
        'GET /api/admin/marketing/homepage': () => ({ data: homepage }),
        'PUT /api/admin/marketing/homepage': (request) => {
          savedHomepage = request.body;
          Object.assign(homepage, request.body);
          request.reply({ statusCode: 200, body: { data: homepage } });
        },
      },
    });

    cy.contains('[role="tab"]', 'Homepage layout').click();
    cy.fillMuiField('Heading (English)', 'Featured movies');
    cy.fillMuiField('Heading (Bangla)', 'নির্বাচিত সিনেমা');
    cy.contains('button', 'Save homepage layout').click();

    cy.contains(
      'Homepage layout saved. Changes will appear on the customer website shortly.'
    ).should('be.visible');
    cy.then(() => {
      expect(savedHomepage.sections[0]).to.include({
        title: 'Featured movies',
        title_bn: 'নির্বাচিত সিনেমা',
        enabled: true,
      });
      expect(savedHomepage.sections[1].key).to.equal('live-now');
      expect(savedHomepage.latest_movies).to.deep.equal(homepage.latest_movies);
    });
  });

  it('creates, edits, and deletes a homepage banner', () => {
    const banners = [];
    let createdBanner;
    let updatedBanner;

    cy.visitAdmin('/dashboard/marketing', {
      permissions: ['admin.access', 'marketing.campaigns.manage', 'marketing.banners.manage'],
      routes: {
        ...marketingBaseRoutes,
        'GET /api/admin/marketing/banners': () => ({ data: banners }),
        'GET /api/admin/marketing/homepage': { data: null },
        'POST /api/admin/marketing/banners': (request) => {
          createdBanner = { id: 72, ...request.body };
          banners.push(createdBanner);
          request.reply({ statusCode: 201, body: { data: createdBanner } });
        },
        'PUT /api/admin/marketing/banners/72': (request) => {
          updatedBanner = { ...banners[0], ...request.body };
          banners[0] = updatedBanner;
          request.reply({ statusCode: 200, body: { data: updatedBanner } });
        },
        'DELETE /api/admin/marketing/banners/72': (request) => {
          banners.splice(0, 1);
          request.reply({ statusCode: 200, body: { message: 'Banner deleted.' } });
        },
      },
    });

    cy.contains('[role="tab"]', 'Homepage banners').click();
    cy.contains('button', 'Create banner').click();
    cy.get('[role="dialog"]').should('be.visible');
    cy.fillMuiField('Internal banner name', 'Ramadan feature');
    cy.fillMuiField('Display title · English', 'Stories for Ramadan');
    cy.fillMuiField('Display title · Bangla', 'রমজানের গল্প');
    cy.get('[role="dialog"]').contains('button', 'Create banner').click();

    cy.get('[role="dialog"]').should('not.exist');
    cy.contains('tr', 'Ramadan feature').should('be.visible');
    cy.then(() => {
      expect(createdBanner).to.include({
        title: 'Ramadan feature',
        type_name: 'Stories for Ramadan',
        type_name_bn: 'রমজানের গল্প',
        banner_for: 'home',
        status: true,
      });
      expect(createdBanner.file_url).to.equal(null);
    });

    cy.contains('tr', 'Ramadan feature').contains('button', 'Edit').click();
    cy.get('[role="dialog"]').should('be.visible');
    cy.fillMuiField('Internal banner name', 'Ramadan family feature');
    cy.get('[role="dialog"]').contains('button', 'Save changes').click();
    cy.contains('tr', 'Ramadan family feature').should('be.visible');
    cy.then(() => expect(updatedBanner.title).to.equal('Ramadan family feature'));

    cy.contains('tr', 'Ramadan family feature').contains('button', 'Delete').click();
    cy.get('[role="dialog"]').contains('button', 'Delete banner').click();
    cy.contains('Ramadan family feature').should('not.exist');
  });
});
