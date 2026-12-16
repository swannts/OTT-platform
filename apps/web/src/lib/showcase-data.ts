import type { HomepageConfig } from '@/lib/api';

export function isShowcaseMode(): boolean {
  return true;
}

const SHOWCASE_GENRES = [
  { id: 1, name: 'Islamic History', name_en: 'Islamic History', name_bn: 'ইসলামের ইতিহাস', poster_image: '/showcase/poster-1.svg' },
  { id: 2, name: 'Documentary', name_en: 'Documentary', name_bn: 'ডকুমেন্টারি', poster_image: '/showcase/poster-2.svg' },
  { id: 3, name: 'Knowledge & Science', name_en: 'Knowledge & Science', name_bn: 'জ্ঞান ও বিজ্ঞান', poster_image: '/showcase/poster-2.svg' },
  { id: 4, name: 'Family Drama', name_en: 'Family Drama', name_bn: 'পারিবারিক নাটক', poster_image: '/showcase/poster-4.svg' },
  { id: 5, name: 'Kids & Animation', name_en: 'Kids & Animation', name_bn: 'শিশু ও অ্যানিমেশন', poster_image: '/showcase/poster-6.svg' },
  { id: 6, name: 'Waz & Bayan', name_en: 'Waz & Bayan', name_bn: 'ওয়াজ ও বয়ান', poster_image: '/showcase/poster-3.svg' },
  { id: 7, name: 'Travel & Heritage', name_en: 'Travel & Heritage', name_bn: 'ভ্রমণ ও ঐতিহ্য', poster_image: '/showcase/poster-3.svg' },
  { id: 8, name: 'Seerah & Biographies', name_en: 'Seerah & Biographies', name_bn: 'সীরাত ও জীবনী', poster_image: '/showcase/poster-5.svg' },
];

const SHOWCASE_MOVIES = [
  {
    id: 'movie-1',
    name: 'The Golden Age of Al-Andalus',
    name_en: 'The Golden Age of Al-Andalus',
    name_bn: 'আন্দালুসের স্বর্ণযুগ',
    description: 'Explore the remarkable era of Al-Andalus, where scholars, architects, and families built a civilization rooted in knowledge and faith.',
    description_en: 'Explore the remarkable era of Al-Andalus, where scholars, architects, and families built a civilization rooted in knowledge and faith.',
    description_bn: 'আন্দালুসের সেই স্বর্ণালী অধ্যায় দেখুন যেখানে জ্ঞান, স্থাপত্য ও বিশ্বাস এক অনন্য সভ্যতা গড়ে তুলেছিল।',
    type: 'movie',
    access: 'paid',
    movie_access: 'paid',
    release_year: 2026,
    duration: '01:45:00',
    imdb_rating: '9.1',
    poster_image: '/showcase/poster-1.svg',
    thumbnail_image: '/showcase/hero-andalus.svg',
    banner_image: '/showcase/hero-andalus.svg',
    is_restricted: 0,
    genre_data: ['Islamic History', 'Documentary'],
    has_content_access: true,
    video_url_input: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerBlazes.mp4',
  },
  {
    id: 'movie-2',
    name: 'Pioneers of Science',
    name_en: 'Pioneers of Science',
    name_bn: 'বিজ্ঞানের অগ্রদূত',
    description: 'From Al-Khwarizmi to Ibn Al-Haytham, discover the thinkers who shaped mathematics, optics, and astronomy.',
    description_en: 'From Al-Khwarizmi to Ibn Al-Haytham, discover the thinkers who shaped mathematics, optics, and astronomy.',
    description_bn: 'আল-খওয়ারিজমি থেকে ইবনুল হাইসাম—গণিত, আলোকবিজ্ঞান ও জ্যোতির্বিজ্ঞানের অগ্রদূতদের গল্প।',
    type: 'movie',
    access: 'paid',
    movie_access: 'paid',
    release_year: 2026,
    duration: '01:28:00',
    imdb_rating: '8.9',
    poster_image: '/showcase/poster-2.svg',
    thumbnail_image: '/showcase/hero-seerah.svg',
    banner_image: '/showcase/hero-seerah.svg',
    is_restricted: 0,
    genre_data: ['Knowledge & Science', 'Documentary'],
    has_content_access: true,
    video_url_input: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ElephantsDream.mp4',
  },
  {
    id: 'movie-3',
    name: 'The Silk Road Caravan',
    name_en: 'The Silk Road Caravan',
    name_bn: 'সিল্ক রোডের কাফেলা',
    description: 'A sweeping journey across Samarkand, Bukhara, and Bengal tracing trade, scholarship, and spiritual brotherhood.',
    description_en: 'A sweeping journey across Samarkand, Bukhara, and Bengal tracing trade, scholarship, and spiritual brotherhood.',
    description_bn: 'সমরকন্দ, বুখারা থেকে বাংলা—ঐতিহাসিক সিল্ক রোড ধরে জ্ঞান ও ভ্রাতৃত্বের যাত্রা।',
    type: 'movie',
    access: 'free',
    movie_access: 'free',
    release_year: 2025,
    duration: '01:18:00',
    imdb_rating: '8.7',
    poster_image: '/showcase/poster-3.svg',
    thumbnail_image: '/showcase/hero-bengal.svg',
    banner_image: '/showcase/hero-bengal.svg',
    is_restricted: 0,
    genre_data: ['Travel & Heritage', 'Documentary'],
    has_content_access: true,
    video_url_input: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerEscapes.mp4',
  },
  {
    id: 'movie-4',
    name: 'Garden of Ethics',
    name_en: 'Garden of Ethics',
    name_bn: 'নৈতিকতার বাগান',
    description: 'A heartwarming family drama from Dhaka highlighting honesty, compassion, and community care.',
    description_en: 'A heartwarming family drama from Dhaka highlighting honesty, compassion, and community care.',
    description_bn: 'সততা, সহমর্মিতা ও পারিবারিক মূল্যবোধ নিয়ে নির্মিত হৃদয়স্পর্শী চলচ্চিত্র।',
    type: 'movie',
    access: 'paid',
    movie_access: 'paid',
    release_year: 2026,
    duration: '01:32:00',
    imdb_rating: '8.8',
    poster_image: '/showcase/poster-4.svg',
    thumbnail_image: '/showcase/poster-4.svg',
    banner_image: '/showcase/hero-andalus.svg',
    is_restricted: 0,
    genre_data: ['Family Drama', 'Kids & Animation'],
    has_content_access: true,
    video_url_input: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerFun.mp4',
  },
  {
    id: 'movie-5',
    name: 'Light of Cordoba',
    name_en: 'Light of Cordoba',
    name_bn: 'কর্দোভার আলো',
    description: 'An exclusive premiere chronicling the libraries and scholars of historic Cordoba.',
    description_en: 'An exclusive premiere chronicling the libraries and scholars of historic Cordoba.',
    description_bn: 'ঐতিহাসিক কর্দোভার গ্রন্থাগার ও মনীষীদের নিয়ে বিশেষ প্রিমিয়ার চলচ্চিত্র।',
    type: 'movie',
    access: 'pay-per-view',
    movie_access: 'pay-per-view',
    price: 149,
    release_year: 2026,
    duration: '01:54:00',
    imdb_rating: '9.0',
    poster_image: '/showcase/poster-5.svg',
    thumbnail_image: '/showcase/poster-5.svg',
    banner_image: '/showcase/hero-seerah.svg',
    is_restricted: 0,
    genre_data: ['Islamic History', 'Seerah & Biographies'],
    has_content_access: false,
    video_url_input: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerJoy.mp4',
  },
  {
    id: 'movie-6',
    name: 'Little Lanterns',
    name_en: 'Little Lanterns',
    name_bn: 'ছোট্ট প্রদীপ',
    description: 'Joyful, safe animated tales teaching kindness, gratitude, and good manners for children.',
    description_en: 'Joyful, safe animated tales teaching kindness, gratitude, and good manners for children.',
    description_bn: 'শিশুদের জন্য কৃতজ্ঞতা, দয়া ও সুন্দর আচরণ শেখার আনন্দময় অ্যানিমেশন গল্প।',
    type: 'movie',
    access: 'free',
    movie_access: 'free',
    release_year: 2026,
    duration: '00:52:00',
    imdb_rating: '8.6',
    poster_image: '/showcase/poster-6.svg',
    thumbnail_image: '/showcase/poster-6.svg',
    banner_image: '/showcase/poster-6.svg',
    is_restricted: 0,
    genre_data: ['Kids & Animation', 'Family Drama'],
    has_content_access: true,
    video_url_input: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerMeltdowns.mp4',
  },
];

const SHOWCASE_TVSHOWS = [
  {
    id: 'series-1',
    name: 'The Andalus Chronicles',
    name_en: 'The Andalus Chronicles',
    name_bn: 'আন্দালুস উপাখ্যান',
    description: 'A flagship historical drama series exploring eight centuries of learning, architecture, and resilience.',
    description_en: 'A flagship historical drama series exploring eight centuries of learning, architecture, and resilience.',
    description_bn: 'আট শতাব্দীর জ্ঞান, স্থাপত্য ও ঐতিহ্যের অসাধারণ ঐতিহাসিক সিরিজ।',
    type: 'tvshow',
    access: 'paid',
    movie_access: 'paid',
    release_year: 2026,
    imdb_rating: '9.3',
    poster_image: '/showcase/poster-1.svg',
    thumbnail_image: '/showcase/hero-andalus.svg',
    banner_image: '/showcase/hero-andalus.svg',
    is_restricted: 0,
    genre_data: ['Islamic History', 'Family Drama'],
    seasons: [{ id: 'season-1', name: 'Season 1', total_episodes: 3 }],
  },
  {
    id: 'series-2',
    name: 'Voices of Bengal',
    name_en: 'Voices of Bengal',
    name_bn: 'বাংলার কণ্ঠস্বর',
    description: 'Documenting centuries of Islamic heritage, mosque architecture, and scholarship across Bangladesh.',
    description_en: 'Documenting centuries of Islamic heritage, mosque architecture, and scholarship across Bangladesh.',
    description_bn: 'বাংলাদেশের শতবর্ষী মসজিদ স্থাপত্য, ইতিহাস ও মনীষীদের জীবনভিত্তিক সিরিজ।',
    type: 'tvshow',
    access: 'paid',
    movie_access: 'paid',
    release_year: 2026,
    imdb_rating: '9.0',
    poster_image: '/showcase/poster-3.svg',
    thumbnail_image: '/showcase/hero-bengal.svg',
    banner_image: '/showcase/hero-bengal.svg',
    is_restricted: 0,
    genre_data: ['Travel & Heritage', 'Documentary'],
    seasons: [{ id: 'season-2', name: 'Season 1', total_episodes: 2 }],
  },
  {
    id: 'series-3',
    name: 'Little Explorers',
    name_en: 'Little Explorers',
    name_bn: 'ছোট্ট অভিযাত্রী',
    description: 'Curious young friends explore nature, animals mentioned in the Quran, and everyday values.',
    description_en: 'Curious young friends explore nature, animals mentioned in the Quran, and everyday values.',
    description_bn: 'প্রকৃতি, কুরআনে বর্ণিত প্রাণী ও নৈতিক মূল্যবোধ নিয়ে শিশুদের প্রিয় সিরিজ।',
    type: 'tvshow',
    access: 'free',
    movie_access: 'free',
    release_year: 2026,
    imdb_rating: '8.8',
    poster_image: '/showcase/poster-6.svg',
    thumbnail_image: '/showcase/poster-6.svg',
    banner_image: '/showcase/poster-6.svg',
    is_restricted: 0,
    genre_data: ['Kids & Animation', 'Family Drama'],
    seasons: [{ id: 'season-3', name: 'Season 1', total_episodes: 2 }],
  },
];

const SHOWCASE_EPISODES = [
  {
    id: 'ep-1',
    name: 'Episode 1: Dawn of Cordoba',
    name_en: 'Episode 1: Dawn of Cordoba',
    name_bn: 'পর্ব ১: কর্দোভার ভোর',
    description: 'Scholars gather in the grand library as a new era of discovery begins.',
    season_id: 'season-1',
    episode_number: 1,
    duration: '00:44:00',
    poster_image: '/showcase/hero-andalus.svg',
    thumbnail_image: '/showcase/hero-andalus.svg',
    access: 'paid',
    video_url_input: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerBlazes.mp4',
  },
  {
    id: 'ep-2',
    name: 'Episode 2: The House of Wisdom',
    name_en: 'Episode 2: The House of Wisdom',
    name_bn: 'পর্ব ২: জ্ঞানের আলোকবর্তিকা',
    description: 'Manuscripts travel from Baghdad to Al-Andalus, uniting cultures through knowledge.',
    season_id: 'season-1',
    episode_number: 2,
    duration: '00:46:00',
    poster_image: '/showcase/poster-2.svg',
    thumbnail_image: '/showcase/hero-seerah.svg',
    access: 'paid',
    video_url_input: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ElephantsDream.mp4',
  },
  {
    id: 'ep-3',
    name: 'Episode 3: Legacy of Light',
    name_en: 'Episode 3: Legacy of Light',
    name_bn: 'পর্ব ৩: আলোর উত্তরাধিকার',
    description: 'Architects and teachers preserve timeless values for future generations.',
    season_id: 'season-1',
    episode_number: 3,
    duration: '00:48:00',
    poster_image: '/showcase/poster-5.svg',
    thumbnail_image: '/showcase/hero-bengal.svg',
    access: 'paid',
    video_url_input: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerEscapes.mp4',
  },
];

const SHOWCASE_VIDEOS = [
  {
    id: 'vid-1',
    name: 'Reflections on Patience & Gratitude',
    name_en: 'Reflections on Patience & Gratitude',
    name_bn: 'সবর ও শোকরের সৌন্দর্য',
    description: 'An uplifting weekly lecture on finding calm and purpose in daily life.',
    type: 'video',
    access: 'free',
    duration: '00:24:00',
    poster_image: '/showcase/poster-4.svg',
    thumbnail_image: '/showcase/poster-4.svg',
    genre_data: ['Waz & Bayan'],
    video_url_input: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerFun.mp4',
  },
  {
    id: 'vid-2',
    name: 'Building a Compassionate Home',
    name_en: 'Building a Compassionate Home',
    name_bn: 'স্নেহময় পরিবার গঠন',
    description: 'Practical guidance for parents and youth on empathy, respect, and communication.',
    type: 'video',
    access: 'free',
    duration: '00:31:00',
    poster_image: '/showcase/poster-6.svg',
    thumbnail_image: '/showcase/poster-6.svg',
    genre_data: ['Family Drama', 'Waz & Bayan'],
    video_url_input: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerJoy.mp4',
  },
];

const SHOWCASE_LIVE_CHANNELS = [
  {
    id: 'live-1',
    name: 'Makkah Live',
    name_en: 'Makkah Live',
    name_bn: 'মক্কা লাইভ',
    description: 'Continuous 24/7 live broadcast from Masjid al-Haram in Makkah.',
    category: 'Sacred Broadcasts',
    category_id: 1,
    access: 'free',
    poster_image: '/showcase/live-makkah.svg',
    thumbnail_image: '/showcase/live-makkah.svg',
    stream_type: 'mp4',
    server_url: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerBlazes.mp4',
  },
  {
    id: 'live-2',
    name: 'Madinah Live',
    name_en: 'Madinah Live',
    name_bn: 'মদিনা লাইভ',
    description: 'Live 24/7 broadcast from Al-Masjid an-Nabawi in Madinah.',
    category: 'Sacred Broadcasts',
    category_id: 1,
    access: 'free',
    poster_image: '/showcase/live-madinah.svg',
    thumbnail_image: '/showcase/live-madinah.svg',
    stream_type: 'mp4',
    server_url: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerEscapes.mp4',
  },
  {
    id: 'live-3',
    name: 'Quran Recitation TV',
    name_en: 'Quran Recitation TV',
    name_bn: 'কুরআন তিলাওয়াত টিভি',
    description: 'Serene, uninterrupted high-definition Quran recitations with Bangla and English translations.',
    category: 'Knowledge & Quran',
    category_id: 2,
    access: 'free',
    poster_image: '/showcase/live-quran.svg',
    thumbnail_image: '/showcase/live-quran.svg',
    stream_type: 'mp4',
    server_url: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerFun.mp4',
  },
  {
    id: 'live-4',
    name: 'TIHD Kids Live',
    name_en: 'TIHD Kids Live',
    name_bn: 'টিআইএইচডি কিডস লাইভ',
    description: 'Curated family-safe animated stories and educational shorts.',
    category: 'Kids & Family',
    category_id: 3,
    access: 'free',
    poster_image: '/showcase/live-kids.svg',
    thumbnail_image: '/showcase/live-kids.svg',
    stream_type: 'mp4',
    server_url: 'https://commondatastorage.googleapis.com/gtv-videos-bucket/sample/ForBiggerMeltdowns.mp4',
  },
];

const SHOWCASE_PLANS = [
  {
    id: 1,
    public_id: 'plan-free',
    name: 'Free Tier',
    name_translations: { en: 'Free Tier', bn: 'ফ্রি টিয়ার' },
    identifier: 'free',
    price: 0,
    currency: 'BDT',
    duration: 'month',
    duration_value: 1,
    description: 'Watch free documentaries, live sacred channels, and family lectures.',
    plan_type: [
      { slug: 'ads', limitation_value: 1 },
      { slug: 'device-limit', limit: '1' },
      { slug: 'profile-limit', limit: '1' },
      { slug: 'max-video-quality', limit: '480p' },
    ],
  },
  {
    id: 2,
    public_id: 'plan-basic',
    name: 'Basic Monthly',
    name_translations: { en: 'Basic Monthly', bn: 'বেসিক মাসিক' },
    identifier: 'basic',
    price: 199,
    currency: 'BDT',
    duration: 'month',
    duration_value: 1,
    description: 'Ad-free HD streaming on mobile and web with two viewer profiles.',
    plan_type: [
      { slug: 'ads', limitation_value: 0 },
      { slug: 'device-limit', limit: '1' },
      { slug: 'profile-limit', limit: '2' },
      { slug: 'max-video-quality', limit: '720p' },
    ],
  },
  {
    id: 3,
    public_id: 'plan-standard',
    name: 'Standard Monthly VIP',
    name_translations: { en: 'Standard Monthly VIP', bn: 'স্ট্যান্ডার্ড মাসিক ভিআইপি' },
    identifier: 'premium',
    price: 399,
    currency: 'BDT',
    duration: 'month',
    duration_value: 1,
    description: 'Full access to all TIHD Originals, Full HD streaming, and 3 family profiles.',
    plan_type: [
      { slug: 'ads', limitation_value: 0 },
      { slug: 'device-limit', limit: '2' },
      { slug: 'profile-limit', limit: '3' },
      { slug: 'max-video-quality', limit: '1080p' },
    ],
  },
];

const SHOWCASE_BLOGS = [
  {
    id: 1,
    slug: 'inside-the-golden-age-of-al-andalus',
    title: 'Inside the Making of The Golden Age of Al-Andalus',
    title_bn: 'আন্দালুসের স্বর্ণযুগ নির্মাণের নেপথ্যে',
    summary: 'How historians, calligraphers, and cinematographers collaborated to bring 10th-century Cordoba to life.',
    content: '<p>Our production team spent eighteen months researching authentic manuscripts, architectural proportions, and musical heritage to craft a faithful, family-friendly historical cinema experience on tihd.tv.</p>',
    image_url: '/showcase/hero-andalus.svg',
    category: 'Behind the Scenes',
    author_name: 'tihd.tv Editorial',
    reading_time: 5,
    created_at: '2026-12-01T10:00:00Z',
  },
  {
    id: 2,
    slug: 'curating-safe-halal-entertainment-for-families',
    title: 'How tihd.tv Curates Safe & Inspiring Stories for Families',
    title_bn: 'পরিবারের জন্য নিরাপদ ও অনুপ্রেরণাদায়ক গল্পের নির্বাচন',
    summary: 'Every title on tihd.tv passes a structured editorial review before reaching your living room.',
    content: '<p>From children’s animation to flagship historical series, our editorial suitability checklist ensures parents and children can explore stories together with complete peace of mind.</p>',
    image_url: '/showcase/poster-4.svg',
    category: 'Editorial',
    author_name: 'tihd.tv Editorial',
    reading_time: 4,
    created_at: '2026-11-24T10:00:00Z',
  },
];

const SHOWCASE_USER = {
  id: 2,
  name: 'Tariq Rahman',
  first_name: 'Tariq',
  last_name: 'Rahman',
  email: 'demo.subscriber@tihd.tv',
  mobile: '+8801700000002',
  user_type: 'user',
  is_subscribe: 1,
  email_verified_at: '2026-11-01T08:00:00Z',
  is_parental_lock_enable: 0,
};

const SHOWCASE_SUBSCRIPTION = {
  has_active_subscription: true,
  days_left: 28,
  is_expired: false,
  is_trial: false,
  plan: {
    id: 3,
    public_id: 'plan-standard',
    name: 'Standard Monthly VIP',
    identifier: 'premium',
  },
  subscription: {
    id: 101,
    plan_id: 3,
    name: 'Standard Monthly VIP',
    status: 'active',
  },
};

const HOMEPAGE_CONFIG: HomepageConfig = {
  sections: [
    { key: 'live-now', enabled: true, title: 'Live Now', title_bn: 'সরাসরি সম্প্রচার', content_ids: null, items: SHOWCASE_LIVE_CHANNELS, more_href: '/live-tv' },
    { key: 'trending-now', enabled: true, title: 'Trending Now', title_bn: 'এখন ট্রেন্ডিং', content_ids: null, items: SHOWCASE_MOVIES, more_href: '/movies' },
    { key: 'top-10', enabled: true, title: 'Top 10 Today', title_bn: 'আজকের শীর্ষ ১০', content_ids: null, items: [...SHOWCASE_MOVIES].slice(0, 5), more_href: '/movies', ranked: true },
    { key: 'popular-tvshows', enabled: true, title: 'TIHD Originals & Series', title_bn: 'টিআইএইচডি অরিজিনালস ও সিরিজ', content_ids: null, items: SHOWCASE_TVSHOWS, more_href: '/tv-shows' },
    { key: 'latest-movies', enabled: true, title: 'Featured Films', title_bn: 'নির্বাচিত চলচ্চিত্র', content_ids: null, items: SHOWCASE_MOVIES, more_href: '/movies' },
  ],
  premium_card: {
    enabled: true,
    title: 'An Endless Journey of Knowledge and Faith',
    description: 'Stream curated Islamic history, family dramas, and live sacred broadcasts across every screen.',
    image_url: '/showcase/hero-andalus.svg',
    cta: 'Explore Collection',
    url: '/explore',
  },
  latest_movies: SHOWCASE_MOVIES as never[],
};

export function getShowcaseResponse(endpoint: string, options: { method?: string; body?: string | FormData | null } = {}): unknown {
  const [rawPath, rawQuery = ''] = endpoint.split('?');
  const path = rawPath.startsWith('/') ? rawPath : `/${rawPath}`;
  const query = new URLSearchParams(rawQuery);
  const method = (options.method || 'GET').toUpperCase();

  // Auth & Profile
  if (path === '/login' || path === '/register') {
    return {
      status: true,
      message: 'Signed in to showcase account',
      data: { ...SHOWCASE_USER, api_token: 'showcase-demo-token' },
      api_token: 'showcase-demo-token',
    };
  }
  if (path === '/logout') return { status: true, message: 'Signed out' };
  if (path === '/v3/profile-details' || path === '/profile-details') {
    return SHOWCASE_USER;
  }
  if (path === '/v3/subscription/user-subscription-status' || path === '/subscription/user-subscription-status') {
    return SHOWCASE_SUBSCRIPTION;
  }
  if (path === '/v3/user-multi-profile/list' || path === '/user-multi-profile/list') {
    return [
      { id: 1, name: 'Tariq', is_child_profile: 0, avatar: '' },
      { id: 2, name: 'Amina (Kids)', is_child_profile: 1, avatar: '' },
    ];
  }

  // Homepage & Config
  if (path === '/v3/homepage-config') return HOMEPAGE_CONFIG;
  if (path === '/v3/banner-data') {
    return SHOWCASE_MOVIES.slice(0, 3).map((m, idx) => ({ ...m, banner_id: idx + 1 }));
  }
  if (path === '/v3/dashboard-detail-data') {
    return {
      slider: SHOWCASE_MOVIES.slice(0, 3),
      continue_watch: [
        { ...SHOWCASE_MOVIES[0], watched_time: 1850, total_time: 6300 },
        { ...SHOWCASE_MOVIES[1], watched_time: 920, total_time: 5280 },
      ],
      latest_movie: SHOWCASE_MOVIES,
      popular_movie: SHOWCASE_MOVIES,
      top_10_movie: SHOWCASE_MOVIES.slice(0, 5),
      pay_per_view: SHOWCASE_MOVIES.filter((m) => m.access === 'pay-per-view'),
      popular_tvshow: SHOWCASE_TVSHOWS,
      free_movie: SHOWCASE_MOVIES.filter((m) => m.access === 'free'),
    };
  }
  if (path === '/genre-list') return SHOWCASE_GENRES;
  if (path === '/v3/seo-settings') {
    return {
      meta_title: 'tihd.tv — Islamic Video Streaming & Live TV',
      meta_description: 'Stream exclusive Islamic series, documentaries, live sacred broadcasts, and family-safe cinema on tihd.tv.',
      meta_keywords: ['tihd.tv', 'Islamic cinema', 'Makkah live', 'Halal streaming'],
      seo_image: '/branding/tihd-monogram.png',
      canonical_url: 'https://tihd.tv',
      google_site_verification: null,
    };
  }
  if (path === '/v3/app-configuration' || path === '/app-configuration') {
    return {
      app_name: 'tihd.tv',
      currency: 'BDT',
      currency_symbol: '৳',
      is_demo_login: true,
    };
  }

  // Catalog Lists & Details
  if (path === '/v3/movie-list' || path === '/movie-list') {
    const genre = query.get('genre_id') || query.get('genre');
    const list = genre
      ? SHOWCASE_MOVIES.filter((m) => m.genre_data.some((g) => g.toLowerCase().includes(String(genre).toLowerCase())) || String(genre) === '1')
      : SHOWCASE_MOVIES;
    return list;
  }
  if (path === '/v3/movie-details') {
    const id = query.get('movie_id') || 'movie-1';
    const movie = SHOWCASE_MOVIES.find((m) => m.id === id) || SHOWCASE_MOVIES[0];
    return {
      ...movie,
      genres: movie.genre_data.map((name, idx) => ({ id: idx + 1, name })),
      casts: [{ id: 1, name: 'Mahmudul Hasan', role: 'Lead Actor' }],
      directors: [{ id: 2, name: 'Dr. Omar Farooq', role: 'Director' }],
      more_items: SHOWCASE_MOVIES.filter((m) => m.id !== movie.id),
      is_watchlist: false,
    };
  }
  if (path === '/v3/tvshow-list') return SHOWCASE_TVSHOWS;
  if (path === '/v3/tvshow-details') {
    const id = query.get('tvshow_id') || 'series-1';
    const show = SHOWCASE_TVSHOWS.find((s) => s.id === id) || SHOWCASE_TVSHOWS[0];
    return {
      ...show,
      genres: show.genre_data.map((name, idx) => ({ id: idx + 1, name })),
      casts: [{ id: 1, name: 'Nusrat Jahan', role: 'Cast' }],
      directors: [{ id: 2, name: 'Dr. Omar Farooq', role: 'Director' }],
      episodes: SHOWCASE_EPISODES,
      is_watchlist: false,
    };
  }
  if (path === '/v3/episode-list') return SHOWCASE_EPISODES;
  if (path === '/v3/episode-details') {
    const id = query.get('episode_id') || 'ep-1';
    return SHOWCASE_EPISODES.find((e) => e.id === id) || SHOWCASE_EPISODES[0];
  }
  if (path === '/v3/video-list') return SHOWCASE_VIDEOS;
  if (path === '/v3/coming-soon') {
    return [
      { ...SHOWCASE_MOVIES[4], release_date: '2026-12-28', is_remind: false },
      { ...SHOWCASE_TVSHOWS[1], release_date: '2027-01-05', is_remind: true },
    ];
  }

  // Live TV
  if (path === '/v3/livetv-dashboard' || path === '/v3/live-tv-dashboard') {
    return {
      category_data: [
        { id: 1, name: 'Sacred Broadcasts', channel_data: SHOWCASE_LIVE_CHANNELS.slice(0, 2) },
        { id: 2, name: 'Knowledge & Quran', channel_data: [SHOWCASE_LIVE_CHANNELS[2]] },
        { id: 3, name: 'Kids & Family', channel_data: [SHOWCASE_LIVE_CHANNELS[3]] },
      ],
      channel_data: SHOWCASE_LIVE_CHANNELS,
    };
  }
  if (path === '/v3/live-tv-details' || path === '/v3/livetv-details') {
    const id = query.get('channel_id') || 'live-1';
    return SHOWCASE_LIVE_CHANNELS.find((c) => c.id === id) || SHOWCASE_LIVE_CHANNELS[0];
  }
  if (path.includes('live-tv') && path.includes('schedule')) {
    return [
      { id: 1, title: 'Live Broadcast & Recitation', start_time: '00:00', end_time: '23:59', is_live: true },
    ];
  }

  // Search
  if (path === '/v3/search-list' || path === '/v3/get-search-data') {
    const q = (query.get('search') || query.get('q') || '').toLowerCase();
    const match = <T extends { name: string }>(arr: T[]) =>
      q ? arr.filter((item) => item.name.toLowerCase().includes(q)) : arr;
    return {
      movieList: match(SHOWCASE_MOVIES),
      tvshowList: match(SHOWCASE_TVSHOWS),
      videoList: match(SHOWCASE_VIDEOS),
      channelList: match(SHOWCASE_LIVE_CHANNELS),
    };
  }

  // Pricing & Checkout
  if (path === '/v3/subscription/plans' || path === '/v3/plan-list') return SHOWCASE_PLANS;
  if (path === '/v3/payment-methods') {
    return {
      sslcommerz: { enabled: true, configured: true, name: 'SSLCOMMERZ' },
      methods: [{ id: 'sslcommerz', name: 'SSLCOMMERZ (bKash, Nagad, Cards)', enabled: true }],
    };
  }
  if (path === '/v3/subscription/calculate-price') {
    const plan = SHOWCASE_PLANS.find((p) => String(p.id) === query.get('plan_id') || p.public_id === query.get('plan_id')) || SHOWCASE_PLANS[2];
    return { subtotal: plan.price, discount: 0, total: plan.price, currency: 'BDT' };
  }

  // Blog & Pages
  if (path === '/v3/blog/posts' || path === '/blog-list') {
    return { data: SHOWCASE_BLOGS, meta: { current_page: 1, last_page: 1, total: SHOWCASE_BLOGS.length } };
  }
  if (path.startsWith('/v3/blog/posts/')) {
    const slug = path.split('/').pop();
    const post = SHOWCASE_BLOGS.find((b) => b.slug === slug) || SHOWCASE_BLOGS[0];
    return { data: post, related: SHOWCASE_BLOGS.filter((b) => b.id !== post.id) };
  }
  if (path === '/page-list') {
    return [
      { id: 1, slug: 'about-us', name: 'About tihd.tv', description: '<p>tihd.tv is a curated Islamic & family-safe streaming platform.</p>' },
      { id: 2, slug: 'privacy-policy', name: 'Privacy Policy', description: '<p>We protect subscriber privacy and never sell personal viewing history.</p>' },
      { id: 3, slug: 'terms-of-service', name: 'Terms of Service', description: '<p>Terms governing tihd.tv streaming memberships in Bangladesh.</p>' },
    ];
  }

  // Watchlist, Continue Watching, Notifications, Billing, Devices, Privacy
  if (path === '/v3/watch-list' || path === '/watch-list') return SHOWCASE_MOVIES.slice(0, 3);
  if (path === '/v3/continue-watch-list') {
    return [
      { ...SHOWCASE_MOVIES[0], watched_time: 1850, total_time: 6300 },
      { ...SHOWCASE_MOVIES[1], watched_time: 920, total_time: 5280 },
    ];
  }
  if (path === '/v3/notification-list') {
    return [
      { id: 'n1', title: 'Welcome to tihd.tv VIP', message: 'Your Standard Monthly VIP membership is active.', is_read: false, created_at: '2026-12-16T00:00:00Z' },
    ];
  }
  if (path === '/v3/billing/history' || path === '/v3/subscription/history') {
    return {
      data: [
        { id: 'TXN-TIHD-202612', plan_name: 'Standard Monthly VIP', amount: 399, currency: 'BDT', status: 'paid', gateway: 'SSLCOMMERZ', created_at: '2026-12-01T08:00:00Z' },
      ],
    };
  }
  if (path === '/v3/devices') {
    return [
      { id: 'dev-1', device_name: 'Chrome on Linux', device_type: 'web', last_active_at: '2026-12-16T08:00:00Z', is_current: true },
    ];
  }
  if (path === '/v3/privacy-requests') return { data: [] };

  // Playback authorization / session / analytics
  if (path === '/v3/playback/authorize') {
    const contentId = query.get('content_id') || 'movie-1';
    const item = [...SHOWCASE_MOVIES, ...SHOWCASE_EPISODES].find((x) => x.id === contentId) || SHOWCASE_MOVIES[0];
    return {
      authorized: true,
      stream_url: item.video_url_input,
      format: 'mp4',
      playback_session_id: 'showcase-session-1',
      media_version: 'v1-showcase',
    };
  }
  if (path.includes('/analytics/') || path.includes('/playback/')) {
    return { status: true, accepted: true };
  }

  // Generic mutation / read fallback
  if (method !== 'GET') {
    return { status: true, message: 'Showcase action completed', data: {} };
  }
  return [];
}
