export const ACCEPTANCE_FIXTURES = {
  plans: {
    free: {
      publicId: '01a25c18-d747-7ea7-8eeb-a434c22d59a3',
      name: 'Free Tier',
      price: 0,
    },
    basicMonthly: {
      publicId: '01a25c18-d76d-790e-93ac-da247aac038e',
      name: 'Basic Monthly',
      price: 199,
    },
    standardMonthly: {
      publicId: '01a25c18-d790-7424-afbc-df0d16e7f515',
      name: 'Standard Monthly',
      price: 399,
    },
    familyMonthly: {
      publicId: '01a25c18-d7b2-713b-9659-ebbe77aef546',
      name: 'Family Monthly',
      price: 799,
    },
  },
  movies: {
    free: {
      id: '9a89793c-cbff-4c78-860e-0d6c2b9a708b',
      title: 'Echoes of Samarkand #6',
    },
    paid: {
      id: '034056b1-572a-41f7-897a-da38bd0d9262',
      title: 'Light of Cordoba #13',
    },
    ppv: {
      id: '3f19a65d-7541-4275-a337-df65d5eec2fd',
      title: 'Little Lanterns #5',
    },
  },
  series: {
    primary: {
      id: '14772480-b7bb-46a7-b8cb-172311fc06b7',
      title: 'Seerah Chronicles #3',
    },
  },
  videos: {
    primary: {
      id: '161',
      title: 'Ethical Reflections #1',
    },
  },
  liveTv: {
    freeChannel: {
      id: '4438c335-7b5e-42b0-ab83-bd31e6c06355',
      name: 'NOOR Live Channel #1',
    },
    paidChannel: {
      id: '73a214d5-161c-4499-ad6e-ef9efeae2209',
      name: 'NOOR Live Channel #2',
    },
  },
  blogs: {
    primary: {
      slug: 'golden-age-islamic-scholarship',
      title: 'Golden Age of Islamic Scholarship',
    },
  },
  pages: {
    about: 'about-noor',
    terms: 'terms-of-service',
    privacy: 'privacy-policy',
    refund: 'refund-policy',
  },
  coupons: {
    valid: 'DEMO20',
    invalid: 'INVALID_NOOR_999',
  },
};
