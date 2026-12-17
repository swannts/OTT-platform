import type { HomepageConfig } from '@/lib/api';

export function isShowcaseMode(): boolean {
  return process.env.NEXT_PUBLIC_SHOWCASE_MODE === 'true' || process.env.NEXT_PUBLIC_SHOWCASE_MODE === '1';
}

const SHOWCASE_GENRES = [
  { id: 1, name: 'Islamic History', name_en: 'Islamic History', name_bn: 'ইসলামের ইতিহাস', poster_image: '/showcase/hero-andalus.jpg' },
  { id: 2, name: 'Documentary', name_en: 'Documentary', name_bn: 'ডকুমেন্টারি', poster_image: '/showcase/hero-seerah.jpg' },
  { id: 3, name: 'Knowledge & Science', name_en: 'Knowledge & Science', name_bn: 'জ্ঞান ও বিজ্ঞান', poster_image: '/showcase/hero-seerah.jpg' },
  { id: 4, name: 'Family Drama', name_en: 'Family Drama', name_bn: 'পারিবারিক নাটক', poster_image: '/showcase/poster-family.jpg' },
  { id: 5, name: 'Kids & Animation', name_en: 'Kids & Animation', name_bn: 'শিশু ও অ্যানিমেশন', poster_image: '/showcase/poster-kids.jpg' },
  { id: 6, name: 'Waz & Bayan', name_en: 'Waz & Bayan', name_bn: 'ওয়াজ ও বয়ান', poster_image: '/showcase/poster-caravan.jpg' },
  { id: 7, name: 'Travel & Heritage', name_en: 'Travel & Heritage', name_bn: 'ভ্রমণ ও ঐতিহ্য', poster_image: '/showcase/poster-caravan.jpg' },
  { id: 8, name: 'Seerah & Biographies', name_en: 'Seerah & Biographies', name_bn: 'সীরাত ও জীবনী', poster_image: '/showcase/hero-bengal.jpg' },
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
    poster_image: '/showcase/hero-andalus.jpg',
    thumbnail_image: '/showcase/hero-andalus.jpg',
    banner_image: '/showcase/hero-andalus.jpg',
    is_restricted: 0,
    genre_data: ['Islamic History', 'Documentary'],
    has_content_access: true,
    trailer_url: '/showcase/highlight-andalus.mp4',
    video_url_input: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/hero-seerah.jpg',
    thumbnail_image: '/showcase/hero-seerah.jpg',
    banner_image: '/showcase/hero-seerah.jpg',
    is_restricted: 0,
    genre_data: ['Knowledge & Science', 'Documentary'],
    has_content_access: true,
    trailer_url: '/showcase/highlight-science.mp4',
    video_url_input: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/poster-caravan.jpg',
    thumbnail_image: '/showcase/poster-caravan.jpg',
    banner_image: '/showcase/poster-caravan.jpg',
    is_restricted: 0,
    genre_data: ['Travel & Heritage', 'Documentary'],
    has_content_access: true,
    trailer_url: '/showcase/highlight-caravan.mp4',
    video_url_input: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/poster-family.jpg',
    thumbnail_image: '/showcase/poster-family.jpg',
    banner_image: '/showcase/poster-family.jpg',
    is_restricted: 0,
    genre_data: ['Family Drama', 'Kids & Animation'],
    has_content_access: true,
    video_url_input: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/poster-cordoba.jpg',
    thumbnail_image: '/showcase/poster-cordoba.jpg',
    banner_image: '/showcase/poster-cordoba.jpg',
    is_restricted: 0,
    genre_data: ['Islamic History', 'Seerah & Biographies'],
    has_content_access: false,
    video_url_input: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/poster-kids.jpg',
    thumbnail_image: '/showcase/poster-kids.jpg',
    banner_image: '/showcase/poster-kids.jpg',
    is_restricted: 0,
    genre_data: ['Kids & Animation', 'Family Drama'],
    has_content_access: true,
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'movie-7',
    name: 'Baghdad: City of Peace',
    name_en: 'Baghdad: City of Peace',
    name_bn: 'বাগদাদ: শান্তির নগরী',
    description: 'Journey to the Abbasid House of Wisdom where astronomers, physicians, and translators illuminated the world.',
    description_en: 'Journey to the Abbasid House of Wisdom where astronomers, physicians, and translators illuminated the world.',
    description_bn: 'আব্বাসীয় বাইতুল হিকমাহর গল্প যেখানে জ্যোতির্বিজ্ঞানী ও চিকিৎসকেরা বিশ্বকে আলোকিত করেছিলেন।',
    type: 'movie',
    access: 'paid',
    movie_access: 'paid',
    release_year: 2026,
    duration: '01:50:00',
    imdb_rating: '9.2',
    poster_image: '/showcase/poster-baghdad.jpg',
    thumbnail_image: '/showcase/poster-baghdad.jpg',
    banner_image: '/showcase/poster-baghdad.jpg',
    is_restricted: 0,
    genre_data: ['Islamic History', 'Knowledge & Science'],
    has_content_access: true,
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'movie-8',
    name: 'Stories of the Prophets',
    name_en: 'Stories of the Prophets',
    name_bn: 'নবীদের গল্প',
    description: 'Inspiring, faithful animated stories for the whole family highlighting patience, courage, and trust in Allah.',
    description_en: 'Inspiring, faithful animated stories for the whole family highlighting patience, courage, and trust in Allah.',
    description_bn: 'সবর, সাহস ও তাওয়াক্কুলের শিক্ষা নিয়ে পুরো পরিবারের জন্য নির্মিত সুন্দর অ্যানিমেশন।',
    type: 'movie',
    access: 'free',
    movie_access: 'free',
    release_year: 2026,
    duration: '01:15:00',
    imdb_rating: '9.0',
    poster_image: '/showcase/poster-scholars.jpg',
    thumbnail_image: '/showcase/poster-scholars.jpg',
    banner_image: '/showcase/poster-scholars.jpg',
    is_restricted: 0,
    genre_data: ['Kids & Animation', 'Seerah & Biographies'],
    has_content_access: true,
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'movie-9',
    name: 'The Scholars of Bengal',
    name_en: 'The Scholars of Bengal',
    name_bn: 'বাংলার মনীষী',
    description: 'A documentary tribute to generations of teachers, writers, and community builders across Bengal.',
    description_en: 'A documentary tribute to generations of teachers, writers, and community builders across Bengal.',
    description_bn: 'বাংলার শতবর্ষী আলেম, শিক্ষক ও সমাজসেবীদের জীবন ও কর্ম নিয়ে প্রামাণ্যচিত্র।',
    type: 'movie',
    access: 'paid',
    movie_access: 'paid',
    release_year: 2026,
    duration: '01:22:00',
    imdb_rating: '8.9',
    poster_image: '/showcase/hero-bengal.jpg',
    thumbnail_image: '/showcase/hero-bengal.jpg',
    banner_image: '/showcase/hero-bengal.jpg',
    is_restricted: 0,
    genre_data: ['Documentary', 'Travel & Heritage'],
    has_content_access: true,
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'movie-10',
    name: 'Night of Qadr',
    name_en: 'Night of Qadr',
    name_bn: 'লাইলাতুল কদর',
    description: 'A deeply moving drama of forgiveness, charity, and family reconciliation during the last ten nights.',
    description_en: 'A deeply moving drama of forgiveness, charity, and family reconciliation during the last ten nights.',
    description_bn: 'ক্ষমা, দানশীলতা ও পারিবারিক সম্প্রীতি নিয়ে নির্মিত হৃদয়স্পর্শী নাটক।',
    type: 'movie',
    access: 'paid',
    movie_access: 'paid',
    release_year: 2026,
    duration: '01:36:00',
    imdb_rating: '9.1',
    poster_image: '/showcase/poster-qadr.jpg',
    thumbnail_image: '/showcase/poster-qadr.jpg',
    banner_image: '/showcase/poster-qadr.jpg',
    is_restricted: 0,
    genre_data: ['Family Drama'],
    has_content_access: true,
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'movie-11',
    name: 'Voyage of Ibn Battuta',
    name_en: 'Voyage of Ibn Battuta',
    name_bn: 'ইবনে বতুতার সফর',
    description: 'Follow the legendary 29-year journey from Tangier to Bengal, Delhi, and beyond.',
    description_en: 'Follow the legendary 29-year journey from Tangier to Bengal, Delhi, and beyond.',
    description_bn: 'তানজাহ থেকে বাংলা পর্যন্ত ইবনে বতুতার ২৯ বছরের ঐতিহাসিক বিশ্বভ্রমণ।',
    type: 'movie',
    access: 'pay-per-view',
    movie_access: 'pay-per-view',
    price: 129,
    release_year: 2026,
    duration: '01:58:00',
    imdb_rating: '9.0',
    poster_image: '/showcase/poster-battuta.jpg',
    thumbnail_image: '/showcase/poster-battuta.jpg',
    banner_image: '/showcase/poster-battuta.jpg',
    is_restricted: 0,
    genre_data: ['Travel & Heritage', 'Islamic History'],
    has_content_access: false,
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'movie-12',
    name: 'Wisdom of Rumi',
    name_en: 'Wisdom of Rumi',
    name_bn: 'রুমির প্রজ্ঞা',
    description: 'An artistic exploration of spiritual poetry, humility, and inner peace.',
    description_en: 'An artistic exploration of spiritual poetry, humility, and inner peace.',
    description_bn: 'আধ্যাত্মিক কবিতা, বিনয় ও আত্মশান্তির অনন্য শৈল্পিক উপস্থাপনা।',
    type: 'movie',
    access: 'free',
    movie_access: 'free',
    release_year: 2025,
    duration: '01:12:00',
    imdb_rating: '8.7',
    poster_image: '/showcase/poster-rumi.jpg',
    thumbnail_image: '/showcase/poster-rumi.jpg',
    banner_image: '/showcase/poster-rumi.jpg',
    is_restricted: 0,
    genre_data: ['Documentary', 'Seerah & Biographies'],
    has_content_access: true,
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'movie-13',
    name: 'Echoes of Al-Quds',
    name_en: 'Echoes of Al-Quds',
    name_bn: 'আল-কুদসের প্রতিধ্বনি',
    description: 'An intimate cinematic chronicle of Jerusalem’s timeless stone alleys, scholars, and living heritage.',
    description_en: 'An intimate cinematic chronicle of Jerusalem’s timeless stone alleys, scholars, and living heritage.',
    description_bn: 'বায়তুল মুকাদ্দাসের চিরন্তন ইতিহাস, স্থাপত্য ও ঐতিহ্যের অনন্য প্রামাণ্য চলচ্চিত্র।',
    type: 'movie',
    access: 'pay-per-view',
    movie_access: 'pay-per-view',
    price: 120,
    release_year: 2026,
    duration: '01:52:00',
    imdb_rating: '9.3',
    poster_image: '/showcase/ppv-jerusalem.jpg',
    thumbnail_image: '/showcase/ppv-jerusalem.jpg',
    banner_image: '/showcase/ppv-jerusalem.jpg',
    is_restricted: 0,
    genre_data: ['Islamic History', 'Documentary'],
    has_content_access: false,
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'movie-14',
    name: 'Jewel of Samarkand',
    name_en: 'Jewel of Samarkand',
    name_bn: 'সমরকন্দের রত্ন',
    description: 'Journey through the turquoise domes of Registan and the Silk Road’s golden age of astronomy.',
    description_en: 'Journey through the turquoise domes of Registan and the Silk Road’s golden age of astronomy.',
    description_bn: 'রেগিস্তানের ফিরোজা গম্বুজ ও সিল্ক রোডের জ্যোতির্বিজ্ঞানের স্বর্ণযুগের গল্প।',
    type: 'movie',
    access: 'pay-per-view',
    movie_access: 'pay-per-view',
    price: 110,
    release_year: 2026,
    duration: '01:48:00',
    imdb_rating: '9.1',
    poster_image: '/showcase/ppv-samarkand.jpg',
    thumbnail_image: '/showcase/ppv-samarkand.jpg',
    banner_image: '/showcase/ppv-samarkand.jpg',
    is_restricted: 0,
    genre_data: ['Travel & Heritage', 'Islamic History'],
    has_content_access: false,
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'movie-15',
    name: 'Dawn of Hattin',
    name_en: 'Dawn of Hattin',
    name_bn: 'হিত্তিনের ভোর',
    description: 'A sweeping historical drama portraying leadership, chivalry, and compassion under Salahuddin Ayyubi.',
    description_en: 'A sweeping historical drama portraying leadership, chivalry, and compassion under Salahuddin Ayyubi.',
    description_bn: 'সালাহউদ্দিন আইয়ুবীর ন্যায়পরায়ণতা, বীরত্ব ও মহত্ত্বের মহাকাব্যিক চলচ্চিত্র।',
    type: 'movie',
    access: 'pay-per-view',
    movie_access: 'pay-per-view',
    price: 140,
    release_year: 2026,
    duration: '02:05:00',
    imdb_rating: '9.4',
    poster_image: '/showcase/ppv-salahuddin.jpg',
    thumbnail_image: '/showcase/ppv-salahuddin.jpg',
    banner_image: '/showcase/ppv-salahuddin.jpg',
    is_restricted: 0,
    genre_data: ['Islamic History', 'Seerah & Biographies'],
    has_content_access: false,
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'movie-16',
    name: 'The Astrolabe Maker',
    name_en: 'The Astrolabe Maker',
    name_bn: 'অ্যাস্ট্রোল্যাব কারিগর',
    description: 'How master craftsmen and astronomers charted the stars across Baghdad, Cairo, and Fez.',
    description_en: 'How master craftsmen and astronomers charted the stars across Baghdad, Cairo, and Fez.',
    description_bn: 'বাগদাদ, কায়রো ও ফেজে দক্ষ কারিগর ও জ্যোতির্বিজ্ঞানীদের নক্ষত্র জয়ের কাহিনী।',
    type: 'movie',
    access: 'pay-per-view',
    movie_access: 'pay-per-view',
    price: 99,
    release_year: 2026,
    duration: '01:38:00',
    imdb_rating: '8.9',
    poster_image: '/showcase/poster-astrolabe.jpg',
    thumbnail_image: '/showcase/poster-astrolabe.jpg',
    banner_image: '/showcase/poster-astrolabe.jpg',
    is_restricted: 0,
    genre_data: ['Knowledge & Science', 'Documentary'],
    has_content_access: false,
    video_url_input: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/series-andalus.jpg',
    thumbnail_image: '/showcase/series-andalus.jpg',
    banner_image: '/showcase/series-andalus.jpg',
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
    poster_image: '/showcase/poster-ottoman.jpg',
    thumbnail_image: '/showcase/poster-ottoman.jpg',
    banner_image: '/showcase/poster-ottoman.jpg',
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
    poster_image: '/showcase/poster-sufi.jpg',
    thumbnail_image: '/showcase/poster-sufi.jpg',
    banner_image: '/showcase/poster-sufi.jpg',
    is_restricted: 0,
    genre_data: ['Kids & Animation', 'Family Drama'],
    seasons: [{ id: 'season-3', name: 'Season 1', total_episodes: 2 }],
  },
  {
    id: 'series-4',
    name: 'Architects of Faith',
    name_en: 'Architects of Faith',
    name_bn: 'বিশ্বাসের স্থপতি',
    description: 'From Mimar Sinan to classical Andalusian courtyards, explore sacred architecture across the ages.',
    description_en: 'From Mimar Sinan to classical Andalusian courtyards, explore sacred architecture across the ages.',
    description_bn: 'মিমার সিনান থেকে আন্দালুসিয়ার প্রাঙ্গণ—ইসলামিক স্থাপত্যের কালজয়ী ইতিহাস।',
    type: 'tvshow',
    access: 'paid',
    movie_access: 'paid',
    release_year: 2026,
    imdb_rating: '9.2',
    poster_image: '/showcase/series-4.jpg',
    thumbnail_image: '/showcase/series-4.jpg',
    banner_image: '/showcase/series-4.jpg',
    is_restricted: 0,
    genre_data: ['Documentary', 'Islamic History'],
    seasons: [{ id: 'season-4', name: 'Season 1', total_episodes: 2 }],
  },
  {
    id: 'series-5',
    name: 'Scholars of Baghdad',
    name_en: 'Scholars of Baghdad',
    name_bn: 'বাগদাদের মনীষী',
    description: 'Inside the House of Wisdom where translators, astronomers, and physicians reshaped human science.',
    description_en: 'Inside the House of Wisdom where translators, astronomers, and physicians reshaped human science.',
    description_bn: 'বাইতুল হিকমাহর বিজ্ঞানীদের অনুবাদ, জ্যোতির্বিজ্ঞান ও চিকিৎসাবিজ্ঞানের অনন্য ইতিহাস।',
    type: 'tvshow',
    access: 'paid',
    movie_access: 'paid',
    release_year: 2026,
    imdb_rating: '9.4',
    poster_image: '/showcase/series-5.jpg',
    thumbnail_image: '/showcase/series-5.jpg',
    banner_image: '/showcase/series-5.jpg',
    is_restricted: 0,
    genre_data: ['Knowledge & Science', 'Islamic History'],
    seasons: [{ id: 'season-5', name: 'Season 1', total_episodes: 2 }],
  },
  {
    id: 'series-6',
    name: 'Lanterns of Home',
    name_en: 'Lanterns of Home',
    name_bn: 'ঘরের প্রদীপ',
    description: 'Heartwarming family drama about three generations navigating faith, kindness, and modern life in Dhaka.',
    description_en: 'Heartwarming family drama about three generations navigating faith, kindness, and modern life in Dhaka.',
    description_bn: 'ঢাকার একটি পরিবারের তিন প্রজন্মের ভালোবাসা, নৈতিকতা ও পারিবারিক বন্ধনের গল্প।',
    type: 'tvshow',
    access: 'free',
    movie_access: 'free',
    release_year: 2026,
    imdb_rating: '8.9',
    poster_image: '/showcase/series-6.jpg',
    thumbnail_image: '/showcase/series-6.jpg',
    banner_image: '/showcase/series-6.jpg',
    is_restricted: 0,
    genre_data: ['Family Drama'],
    seasons: [{ id: 'season-6', name: 'Season 1', total_episodes: 2 }],
  },
  {
    id: 'series-7',
    name: 'Nights of Cordoba',
    name_en: 'Nights of Cordoba',
    name_bn: 'কর্দোভার রজনী',
    description: 'Stories of artisans, poets, and guardians of knowledge in medieval Islamic Spain.',
    description_en: 'Stories of artisans, poets, and guardians of knowledge in medieval Islamic Spain.',
    description_bn: 'মধ্যযুগীয় স্পেনের কারিগর, কবি ও জ্ঞানসাধকদের জীবনভিত্তিক ধারাবাহিক নাটক।',
    type: 'tvshow',
    access: 'paid',
    movie_access: 'paid',
    release_year: 2026,
    imdb_rating: '9.1',
    poster_image: '/showcase/series-7.jpg',
    thumbnail_image: '/showcase/series-7.jpg',
    banner_image: '/showcase/series-7.jpg',
    is_restricted: 0,
    genre_data: ['Islamic History', 'Family Drama'],
    seasons: [{ id: 'season-7', name: 'Season 1', total_episodes: 2 }],
  },
  {
    id: 'series-8',
    name: 'Tigris & Minarets',
    name_en: 'Tigris & Minarets',
    name_bn: 'দজলা ও মিনার',
    description: 'Tracing cultural routes from Baghdad to Samarkand through living communities and manuscripts.',
    description_en: 'Tracing cultural routes from Baghdad to Samarkand through living communities and manuscripts.',
    description_bn: 'বাগদাদ থেকে সমরকন্দ—ইতিহাস, পাণ্ডুলিপি ও সংস্কৃতির ভ্রমণ প্রামাণ্য সিরিজ।',
    type: 'tvshow',
    access: 'paid',
    movie_access: 'paid',
    release_year: 2025,
    imdb_rating: '9.0',
    poster_image: '/showcase/series-8.jpg',
    thumbnail_image: '/showcase/series-8.jpg',
    banner_image: '/showcase/series-8.jpg',
    is_restricted: 0,
    genre_data: ['Travel & Heritage', 'Documentary'],
    seasons: [{ id: 'season-8', name: 'Season 1', total_episodes: 2 }],
  },
  {
    id: 'series-9',
    name: 'Paths of Reflection',
    name_en: 'Paths of Reflection',
    name_bn: 'আত্মশুদ্ধির পথ',
    description: 'Evening reflections on gratitude, character, and spiritual tranquility for the whole family.',
    description_en: 'Evening reflections on gratitude, character, and spiritual tranquility for the whole family.',
    description_bn: 'কৃতজ্ঞতা, চরিত্র গঠন ও আত্মিক প্রশান্তির ওপর পারিবারিক ও শিক্ষামূলক সিরিজ।',
    type: 'tvshow',
    access: 'free',
    movie_access: 'free',
    release_year: 2026,
    imdb_rating: '8.8',
    poster_image: '/showcase/series-9.jpg',
    thumbnail_image: '/showcase/series-9.jpg',
    banner_image: '/showcase/series-9.jpg',
    is_restricted: 0,
    genre_data: ['Waz & Bayan', 'Documentary'],
    seasons: [{ id: 'season-9', name: 'Season 1', total_episodes: 2 }],
  },
  {
    id: 'series-10',
    name: 'Caravans of Mercy',
    name_en: 'Caravans of Mercy',
    name_bn: 'করুণার কাফেলা',
    description: 'Following the footsteps of great travelers, merchants, and scholars across historic trade routes.',
    description_en: 'Following the footsteps of great travelers, merchants, and scholars across historic trade routes.',
    description_bn: 'ঐতিহাসিক বাণিজ্যপথ ধরে পরিব্রাজক ও আলেমদের মানবতার যাত্রা।',
    type: 'tvshow',
    access: 'paid',
    movie_access: 'paid',
    release_year: 2026,
    imdb_rating: '9.1',
    poster_image: '/showcase/series-10.jpg',
    thumbnail_image: '/showcase/series-10.jpg',
    banner_image: '/showcase/series-10.jpg',
    is_restricted: 0,
    genre_data: ['Seerah & Biographies', 'Travel & Heritage'],
    seasons: [{ id: 'season-10', name: 'Season 1', total_episodes: 2 }],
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
    poster_image: '/showcase/hero-andalus.jpg',
    thumbnail_image: '/showcase/hero-andalus.jpg',
    access: 'paid',
    video_url_input: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/hero-seerah.jpg',
    thumbnail_image: '/showcase/hero-seerah.jpg',
    access: 'paid',
    video_url_input: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/hero-bengal.jpg',
    thumbnail_image: '/showcase/hero-bengal.jpg',
    access: 'paid',
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-4',
    name: 'Episode 1: Domes of Light',
    name_en: 'Episode 1: Domes of Light',
    name_bn: 'পর্ব ১: আলোর গম্বুজ',
    description: 'Discover the geometry and acoustics of classical mosque courtyards.',
    season_id: 'season-4',
    episode_number: 1,
    duration: '00:42:00',
    poster_image: '/showcase/series-4.jpg',
    thumbnail_image: '/showcase/series-4.jpg',
    access: 'paid',
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-5',
    name: 'Episode 1: The Translation Movement',
    name_en: 'Episode 1: The Translation Movement',
    name_bn: 'পর্ব ১: অনুবাদ আন্দোলন',
    description: 'Inside Baghdad’s scholarly guilds and astronomical observatories.',
    season_id: 'season-5',
    episode_number: 1,
    duration: '00:45:00',
    poster_image: '/showcase/series-5.jpg',
    thumbnail_image: '/showcase/series-5.jpg',
    access: 'paid',
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-6',
    name: 'Episode 1: Ramadan Table',
    name_en: 'Episode 1: Ramadan Table',
    name_bn: 'পর্ব ১: ইফতারের টেবিল',
    description: 'Neighbors and family reunite in Old Dhaka for an unforgettable evening.',
    season_id: 'season-6',
    episode_number: 1,
    duration: '00:36:00',
    poster_image: '/showcase/series-6.jpg',
    thumbnail_image: '/showcase/series-6.jpg',
    access: 'free',
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-7',
    name: 'Episode 1: Lanterns of the Guadalquivir',
    name_en: 'Episode 1: Lanterns of the Guadalquivir',
    name_bn: 'পর্ব ১: কর্দোভার প্রদীপ',
    description: 'A young calligrapher arrives in Cordoba seeking mentorship.',
    season_id: 'season-7',
    episode_number: 1,
    duration: '00:44:00',
    poster_image: '/showcase/series-7.jpg',
    thumbnail_image: '/showcase/series-7.jpg',
    access: 'paid',
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-8',
    name: 'Episode 1: Crossing the Tigris',
    name_en: 'Episode 1: Crossing the Tigris',
    name_bn: 'পর্ব ১: দজলা পারাপার',
    description: 'Tracing historic bridges, markets, and libraries along the river.',
    season_id: 'season-8',
    episode_number: 1,
    duration: '00:41:00',
    poster_image: '/showcase/series-8.jpg',
    thumbnail_image: '/showcase/series-8.jpg',
    access: 'paid',
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-9',
    name: 'Episode 1: The Gift of Patience',
    name_en: 'Episode 1: The Gift of Patience',
    name_bn: 'পর্ব ১: ধৈর্যের পুরস্কার',
    description: 'Practical wisdom on calmness, gratitude, and daily mindfulness.',
    season_id: 'season-9',
    episode_number: 1,
    duration: '00:28:00',
    poster_image: '/showcase/series-9.jpg',
    thumbnail_image: '/showcase/series-9.jpg',
    access: 'free',
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-10',
    name: 'Episode 1: Oasis of Knowledge',
    name_en: 'Episode 1: Oasis of Knowledge',
    name_bn: 'পর্ব ১: জ্ঞানের মরূদ্যান',
    description: 'Travelers share manuscripts and hospitality across desert caravanserais.',
    season_id: 'season-10',
    episode_number: 1,
    duration: '00:47:00',
    poster_image: '/showcase/series-10.jpg',
    thumbnail_image: '/showcase/series-10.jpg',
    access: 'paid',
    video_url_input: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/video-seerah.jpg',
    thumbnail_image: '/showcase/video-seerah.jpg',
    genre_data: ['Waz & Bayan'],
    video_url_input: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/video-tajweed.jpg',
    thumbnail_image: '/showcase/video-tajweed.jpg',
    genre_data: ['Family Drama', 'Waz & Bayan'],
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'vid-3',
    name: 'Mastery of Al-Khwarizmi',
    name_en: 'Mastery of Al-Khwarizmi',
    name_bn: 'আল-খওয়ারিজমির জ্ঞানসাধনা',
    description: 'An accessible short documentary on how algebra and algorithms transformed human knowledge.',
    type: 'video',
    access: 'free',
    duration: '00:19:00',
    poster_image: '/showcase/poster-khwarizmi.jpg',
    thumbnail_image: '/showcase/poster-khwarizmi.jpg',
    genre_data: ['Knowledge & Science'],
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-4',
    name: 'Episode 1: Domes of Light',
    name_en: 'Episode 1: Domes of Light',
    name_bn: 'পর্ব ১: আলোর গম্বুজ',
    description: 'Discover the geometry and acoustics of classical mosque courtyards.',
    season_id: 'season-4',
    episode_number: 1,
    duration: '00:42:00',
    poster_image: '/showcase/series-4.jpg',
    thumbnail_image: '/showcase/series-4.jpg',
    access: 'paid',
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-5',
    name: 'Episode 1: The Translation Movement',
    name_en: 'Episode 1: The Translation Movement',
    name_bn: 'পর্ব ১: অনুবাদ আন্দোলন',
    description: 'Inside Baghdad’s scholarly guilds and astronomical observatories.',
    season_id: 'season-5',
    episode_number: 1,
    duration: '00:45:00',
    poster_image: '/showcase/series-5.jpg',
    thumbnail_image: '/showcase/series-5.jpg',
    access: 'paid',
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-6',
    name: 'Episode 1: Ramadan Table',
    name_en: 'Episode 1: Ramadan Table',
    name_bn: 'পর্ব ১: ইফতারের টেবিল',
    description: 'Neighbors and family reunite in Old Dhaka for an unforgettable evening.',
    season_id: 'season-6',
    episode_number: 1,
    duration: '00:36:00',
    poster_image: '/showcase/series-6.jpg',
    thumbnail_image: '/showcase/series-6.jpg',
    access: 'free',
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-7',
    name: 'Episode 1: Lanterns of the Guadalquivir',
    name_en: 'Episode 1: Lanterns of the Guadalquivir',
    name_bn: 'পর্ব ১: কর্দোভার প্রদীপ',
    description: 'A young calligrapher arrives in Cordoba seeking mentorship.',
    season_id: 'season-7',
    episode_number: 1,
    duration: '00:44:00',
    poster_image: '/showcase/series-7.jpg',
    thumbnail_image: '/showcase/series-7.jpg',
    access: 'paid',
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-8',
    name: 'Episode 1: Crossing the Tigris',
    name_en: 'Episode 1: Crossing the Tigris',
    name_bn: 'পর্ব ১: দজলা পারাপার',
    description: 'Tracing historic bridges, markets, and libraries along the river.',
    season_id: 'season-8',
    episode_number: 1,
    duration: '00:41:00',
    poster_image: '/showcase/series-8.jpg',
    thumbnail_image: '/showcase/series-8.jpg',
    access: 'paid',
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-9',
    name: 'Episode 1: The Gift of Patience',
    name_en: 'Episode 1: The Gift of Patience',
    name_bn: 'পর্ব ১: ধৈর্যের পুরস্কার',
    description: 'Practical wisdom on calmness, gratitude, and daily mindfulness.',
    season_id: 'season-9',
    episode_number: 1,
    duration: '00:28:00',
    poster_image: '/showcase/series-9.jpg',
    thumbnail_image: '/showcase/series-9.jpg',
    access: 'free',
    video_url_input: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'ep-10',
    name: 'Episode 1: Oasis of Knowledge',
    name_en: 'Episode 1: Oasis of Knowledge',
    name_bn: 'পর্ব ১: জ্ঞানের মরূদ্যান',
    description: 'Travelers share manuscripts and hospitality across desert caravanserais.',
    season_id: 'season-10',
    episode_number: 1,
    duration: '00:47:00',
    poster_image: '/showcase/series-10.jpg',
    thumbnail_image: '/showcase/series-10.jpg',
    access: 'paid',
    video_url_input: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/live-makkah.jpg',
    thumbnail_image: '/showcase/live-makkah.jpg',
    stream_type: 'mp4',
    server_url: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/live-madinah.jpg',
    thumbnail_image: '/showcase/live-madinah.jpg',
    stream_type: 'mp4',
    server_url: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/live-quran.jpg',
    thumbnail_image: '/showcase/live-quran.jpg',
    stream_type: 'mp4',
    server_url: '/fixtures/sample-playback.mp4',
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
    poster_image: '/showcase/live-academy.jpg',
    thumbnail_image: '/showcase/live-academy.jpg',
    stream_type: 'mp4',
    server_url: '/fixtures/sample-playback.mp4',
  },
  {
    id: 'live-5',
    name: 'Al-Aqsa Heritage Live',
    name_en: 'Al-Aqsa Heritage Live',
    name_bn: 'আল-আকসা লাইভ',
    description: 'Live cultural and architectural feed from the historic Al-Aqsa sanctuary.',
    category: 'Sacred Broadcasts',
    category_id: 1,
    access: 'free',
    poster_image: '/showcase/live-aqsa.jpg',
    thumbnail_image: '/showcase/live-aqsa.jpg',
    stream_type: 'mp4',
    server_url: '/fixtures/sample-playback.mp4',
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
    image_url: '/showcase/hero-andalus.jpg',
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
    image_url: '/showcase/poster-family.jpg',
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
    { key: 'trending-now', enabled: true, title: 'Trending Now', title_bn: 'এখন ট্রেন্ডিং', content_ids: null, items: SHOWCASE_MOVIES.slice(0, 8), more_href: '/movies' },
    { key: 'top-10', enabled: true, title: 'Top 10 in Bangladesh Today', title_bn: 'আজকের শীর্ষ ১০', content_ids: null, items: SHOWCASE_MOVIES.slice(0, 10), more_href: '/movies', ranked: true },
    { key: 'popular-tvshows', enabled: true, title: 'TIHD Originals & Series', title_bn: 'টিআইএইচডি অরিজিনালস ও সিরিজ', content_ids: null, items: SHOWCASE_TVSHOWS, more_href: '/tv-shows' },
    {
      key: 'islamic-history',
      enabled: true,
      title: 'Islamic History & Civilizations',
      title_bn: 'ইসলামের ইতিহাস ও সভ্যতা',
      content_ids: null,
      items: SHOWCASE_MOVIES.filter((m) => m.genre_data.includes('Islamic History') || m.genre_data.includes('Seerah & Biographies')),
      more_href: '/movies',
    },
    {
      key: 'latest-movies',
      enabled: true,
      title: 'New & Exclusive Releases',
      title_bn: 'নতুন ও এক্সক্লুসিভ রিলিজ',
      content_ids: null,
      items: [...SHOWCASE_MOVIES].reverse().slice(0, 8),
      more_href: '/movies',
    },
    {
      key: 'family-drama',
      enabled: true,
      title: 'Family & Drama',
      title_bn: 'পারিবারিক নাটক ও গল্প',
      content_ids: null,
      items: SHOWCASE_MOVIES.filter((m) => m.genre_data.includes('Family Drama')),
      more_href: '/movies',
    },
    {
      key: 'science-documentaries',
      enabled: true,
      title: 'Science & Documentaries',
      title_bn: 'বিজ্ঞান ও প্রামাণ্যচিত্র',
      content_ids: null,
      items: SHOWCASE_MOVIES.filter((m) => m.genre_data.includes('Documentary') || m.genre_data.includes('Knowledge & Science')),
      more_href: '/movies',
    },
    {
      key: 'free-to-watch',
      enabled: true,
      title: 'Free to Watch',
      title_bn: 'বিনামূল্যে দেখুন',
      content_ids: null,
      items: SHOWCASE_MOVIES.filter((m) => m.access === 'free'),
      more_href: '/movies',
    },
    {
      key: 'pay-per-view',
      enabled: true,
      title: 'Pay-Per-View Premieres',
      title_bn: 'পে-পার-ভিউ প্রিমিয়ার',
      content_ids: null,
      items: SHOWCASE_MOVIES.filter((m) => m.access === 'pay-per-view'),
      more_href: '/movies',
    },
  ],
  premium_card: {
    enabled: true,
    title: 'An Endless Journey of Knowledge and Faith',
    description: 'Stream curated Islamic history, family dramas, and live sacred broadcasts across every screen.',
    image_url: '/showcase/hero-andalus.jpg',
    cta: 'Explore Collection',
    url: '/explore',
  },
  latest_movies: SHOWCASE_MOVIES as never[],
};

const SHOWCASE_PAGES = [
  {
    id: 1,
    slug: 'about-us',
    name: 'About tihd.tv',
    name_bn: 'tihd.tv সম্পর্কে',
    description: `
      <h2>Our Mission</h2>
      <p><strong>tihd.tv</strong> is a dedicated Islamic, educational, and family-safe OTT streaming platform built for households in Bangladesh and around the world. We bring together historical cinema, science and heritage documentaries, children’s animation, and 24/7 live sacred broadcasts in one calm, ad-free destination.</p>
      <h2>Editorial & Family Standards</h2>
      <p>Every film, series, lecture, and live channel on tihd.tv undergoes a structured suitability review before publication. Families can rely on clear age-appropriate categories, dedicated Kids Profiles, and optional parental PIN controls.</p>
      <h2>Available Across Your Screens</h2>
      <ul>
        <li>Modern desktop and mobile web browsers in English and Bangla.</li>
        <li>Adaptive high-definition playback up to 1080p for VIP subscribers.</li>
        <li>24/7 live streaming including Makkah Live, Madinah Live, and Quran Recitation TV.</li>
      </ul>
      <h2>Contact Us</h2>
      <p>For editorial, partnership, or viewer support inquiries, reach us at <strong>support@tihd.tv</strong>.</p>
    `,
    description_bn: `
      <h2>আমাদের লক্ষ্য</h2>
      <p><strong>tihd.tv</strong> হলো বাংলাদেশ ও বিশ্বজুড়ে পরিবারের জন্য নির্মিত একটি ইসলামিক, শিক্ষামূলক ও নিরাপদ ওটিটি স্ট্রিমিং প্ল্যাটফর্ম। ঐতিহাসিক চলচ্চিত্র, বিজ্ঞান ও ঐতিহ্যবিষয়ক ডকুমেন্টারি, শিশুদের অ্যানিমেশন এবং ২৪/৭ সরাসরি সম্প্রচার এখানে একসাথে পাওয়া যায়।</p>
      <h2>সম্পাদকীয় ও পারিবারিক মানদণ্ড</h2>
      <p>tihd.tv-তে প্রকাশিত প্রতিটি সিনেমা, সিরিজ, ওয়াজ ও লাইভ চ্যানেল যথাযথ পর্যালোচনার পর যুক্ত করা হয়। পরিবারগুলোর জন্য রয়েছে আলাদা কিডস প্রোফাইল ও প্যারেন্টাল পিন সুবিধা।</p>
      <h2>সব ডিভাইসে উপভোগ করুন</h2>
      <ul>
        <li>ইংরেজি ও বাংলা ভাষায় মোবাইল ও ডেস্কটপ ব্রাউজারে সহজ ব্যবহার।</li>
        <li>ভিআইপি গ্রাহকদের জন্য বিজ্ঞাপনমুক্ত ১০৮০পি এইচডি স্ট্রিমিং।</li>
        <li>মক্কা লাইভ, মদিনা লাইভ ও কুরআন তিলাওয়াত টিভিসহ ২৪/৭ সরাসরি সম্প্রচার।</li>
      </ul>
      <h2>যোগাযোগ</h2>
      <p>যেকোনো সহায়তা বা মতামতের জন্য ইমেইল করুন: <strong>support@tihd.tv</strong>।</p>
    `,
  },
  {
    id: 2,
    slug: 'privacy-policy',
    name: 'Privacy Policy',
    name_bn: 'গোপনীয়তা নীতি',
    description: `
      <h2>1. Information We Collect</h2>
      <p>We collect only the information necessary to operate your <strong>tihd.tv</strong> account, deliver video playback, and process BDT membership payments securely via SSLCOMMERZ.</p>
      <ul>
        <li><strong>Account details:</strong> Name, email address, optional mobile number, and viewer profile preferences.</li>
        <li><strong>Playback & device telemetry:</strong> Active session tokens, selected language, and anonymized streaming quality metrics when consented.</li>
        <li><strong>Billing records:</strong> Transaction references and subscription status (card/mobile wallet credentials are handled strictly by SSLCOMMERZ, never stored on our servers).</li>
      </ul>
      <h2>2. How We Use & Protect Data</h2>
      <p>We never sell, rent, or trade your personal information or viewing history to third-party advertisers. All authenticated sessions use encrypted transport and HttpOnly cookies.</p>
      <h2>3. Your Privacy Rights</h2>
      <p>You may review your consent preferences anytime from the footer’s Analytics Preferences control, or request a full data export or account deletion directly from <strong>Account → Privacy</strong>.</p>
    `,
    description_bn: `
      <h2>১. আমরা যে তথ্য সংগ্রহ করি</h2>
      <p><strong>tihd.tv</strong> অ্যাকাউন্ট পরিচালনা, ভিডিও স্ট্রিমিং এবং SSLCOMMERZ-এর মাধ্যমে নিরাপদ পেমেন্ট নিশ্চিত করতে কেবল প্রয়োজনীয় তথ্য সংগ্রহ করা হয়।</p>
      <ul>
        <li><strong>অ্যাকাউন্টের তথ্য:</strong> নাম, ইমেইল, মোবাইল নম্বর ও প্রোফাইল পছন্দসমূহ।</li>
        <li><strong>প্লেব্যাক ও ডিভাইস তথ্য:</strong> সেশন টোকেন, পছন্দের ভাষা এবং আপনার সম্মতি সাপেক্ষে বেনামী স্ট্রিমিং মানের তথ্য।</li>
        <li><strong>বিলিং তথ্য:</strong> লেনদেনের রেফারেন্স ও সাবস্ক্রিপশন অবস্থা (কার্ড বা মোবাইল ওয়ালেট তথ্য সম্পূর্ণভাবে SSLCOMMERZ দ্বারা প্রক্রিয়াজাত হয়)।</li>
      </ul>
      <h2>২. তথ্যের সুরক্ষা</h2>
      <p>আমরা কখনোই আপনার ব্যক্তিগত তথ্য বা দেখার ইতিহাস তৃতীয় পক্ষের বিজ্ঞাপনদাতাদের কাছে বিক্রি বা শেয়ার করি না।</p>
      <h2>৩. আপনার অধিকার</h2>
      <p>আপনি যেকোনো সময় <strong>অ্যাকাউন্ট → প্রাইভেসি</strong> থেকে তথ্যের কপি বা অ্যাকাউন্ট মুছে ফেলার অনুরোধ করতে পারেন।</p>
    `,
  },
  {
    id: 3,
    slug: 'terms-of-service',
    name: 'Terms of Service',
    name_bn: 'সেবার শর্তাবলি',
    description: `
      <h2>1. Acceptance of Terms</h2>
      <p>By creating an account, browsing, or subscribing to <strong>tihd.tv</strong>, you agree to these Terms of Service and our Privacy Policy. These terms govern your use of the website, mobile apps, and TV applications.</p>
      <h2>2. Membership & BDT Billing</h2>
      <ul>
        <li>Paid memberships and Pay-Per-View (PPV) rentals are billed in Bangladeshi Taka (BDT) exclusively through SSLCOMMERZ.</li>
        <li>Your subscription grants immediate access to included VIP titles and ad-free HD streaming for the active billing period.</li>
        <li>You may cancel renewal at any time from <strong>Account → Billing</strong> without cancellation penalties; access continues until the end of the current paid cycle.</li>
      </ul>
      <h2>3. Acceptable Household Use</h2>
      <p>Content on tihd.tv is licensed for personal, non-commercial household viewing only. Simultaneous streams and active profiles are subject to your plan’s device and profile limits. Redistributing, recording, or circumvention of playback protection is strictly prohibited.</p>
      <h2>4. Content Standards & Availability</h2>
      <p>Catalog availability may vary by licensing window. We reserve the right to update titles, schedules, or plan features with reasonable notice to subscribers.</p>
      <h2>5. Contact & Governing Law</h2>
      <p>These terms are governed by the laws of Bangladesh. For legal or billing inquiries, contact <strong>support@tihd.tv</strong>.</p>
    `,
    description_bn: `
      <h2>১. শর্তাবলি গ্রহণ</h2>
      <p><strong>tihd.tv</strong> ওয়েবসাইট, মোবাইল বা টিভি অ্যাপ ব্যবহার ও সাবস্ক্রাইব করার মাধ্যমে আপনি এই সেবার শর্তাবলি এবং গোপনীয়তা নীতিতে সম্মত হচ্ছেন।</p>
      <h2>২. মেম্বারশিপ ও টাকায় (BDT) বিলিং</h2>
      <ul>
        <li>সকল পেইড সাবস্ক্রিপশন ও পে-পার-ভিউ (PPV) রেন্টাল SSLCOMMERZ-এর মাধ্যমে বাংলাদেশি টাকায় (BDT) পরিশোধযোগ্য।</li>
        <li>সক্রিয় মেম্বারশিপের মেয়াদকালে আপনি সকল ভিআইপি কনটেন্ট ও বিজ্ঞাপনমুক্ত এইচডি স্ট্রিমিং উপভোগ করতে পারবেন।</li>
        <li><strong>অ্যাকাউন্ট → বিলিং</strong> থেকে যেকোনো সময় কোনো জরিমানা ছাড়াই রিনিউয়াল বাতিল করা যাবে; বর্তমান মেয়াদ শেষ হওয়া পর্যন্ত সেবা চালু থাকবে।</li>
      </ul>
      <h2>৩. অনুমোদিত ব্যবহার</h2>
      <p>tihd.tv-র সকল কনটেন্ট কেবল ব্যক্তিগত ও পারিবারিক দেখার জন্য। কনটেন্ট ডাউনলোড করে পুনঃবিতরণ বা বাণিজ্যিক ব্যবহার সম্পূর্ণ নিষিদ্ধ।</p>
      <h2>৪. যোগাযোগ</h2>
      <p>যেকোনো প্রশ্ন বা আইনি যোগাযোগের জন্য ইমেইল করুন: <strong>support@tihd.tv</strong>।</p>
    `,
  },
  {
    id: 4,
    slug: 'refund-policy',
    name: 'Refund Policy',
    name_bn: 'রিফান্ড নীতিমালা',
    description: `
      <h2>1. Transparent Cancellation</h2>
      <p>You may cancel your recurring <strong>tihd.tv</strong> VIP membership at any time from <strong>Account → Billing</strong>. Cancellation stops future charges immediately while preserving your access through the end of your paid period.</p>
      <h2>2. Eligible Refund Cases</h2>
      <ul>
        <li>Duplicate or accidental double charges on the same billing cycle.</li>
        <li>Confirmed payment deduction where subscription or PPV entitlement failed to activate.</li>
        <li>Unauthorized transactions verified with SSLCOMMERZ support records.</li>
      </ul>
      <h2>3. Processing Timeline</h2>
      <p>Approved refunds are returned to the original SSLCOMMERZ payment method (bKash, Nagad, or bank card) within <strong>7–10 business days</strong>. Contact <strong>support@tihd.tv</strong> with your transaction ID for assistance.</p>
    `,
    description_bn: `
      <h2>১. সহজ বাতিলকরণ</h2>
      <p><strong>অ্যাকাউন্ট → বিলিং</strong> থেকে যেকোনো সময় রিনিউয়াল বাতিল করা যায়। এতে পরবর্তী বিল বন্ধ হয়ে যাবে এবং চলমান মেয়াদ পর্যন্ত সেবা চালু থাকবে।</p>
      <h2>২. রিফান্ডের যোগ্য ক্ষেত্রসমূহ</h2>
      <ul>
        <li>একই বিলিং চক্রে ভুলবশত একাধিকবার টাকা কাটা হলে।</li>
        <li>পেমেন্ট সম্পন্ন হওয়ার পরও সাবস্ক্রিপশন বা PPV অ্যাক্সেস চালু না হলে।</li>
        <li>অননুমোদিত লেনদেন প্রমাণিত হলে।</li>
      </ul>
      <h2>৩. রিফান্ড সময়সীমা</h2>
      <p>অনুমোদিত রিফান্ড <strong>৭–১০ কর্মদিবসের</strong> মধ্যে মূল পেমেন্ট মাধ্যমে (বিকাশ, নগদ বা কার্ড) ফেরত দেওয়া হয়। সহায়তার জন্য <strong>support@tihd.tv</strong>-এ যোগাযোগ করুন।</p>
    `,
  },
  {
    id: 5,
    slug: 'faq',
    name: 'Frequently Asked Questions',
    name_bn: 'সচরাচর জিজ্ঞাসিত প্রশ্ন',
    description: '<p>Find answers to common questions about tihd.tv memberships, payments, and supported devices.</p>',
    description_bn: '<p>tihd.tv মেম্বারশিপ, পেমেন্ট এবং সমর্থিত ডিভাইস সম্পর্কে সাধারণ প্রশ্নের উত্তর জানুন।</p>',
  },
  {
    id: 6,
    slug: 'help-center',
    name: 'Help Center & Supported Devices',
    name_bn: 'সহায়তা কেন্দ্র ও সমর্থিত ডিভাইস',
    description: `
      <h2>Supported Browsers & Devices</h2>
      <ul>
        <li><strong>Web:</strong> Latest Chrome, Firefox, Safari, and Microsoft Edge on Windows, macOS, and Linux.</li>
        <li><strong>Mobile & Tablet:</strong> Android 10+ and iOS 15+ browsers and companion apps.</li>
        <li><strong>Smart TV:</strong> Android TV and modern Smart TV browsers.</li>
      </ul>
      <h2>Playback Troubleshooting</h2>
      <p>If a stream buffers or fails to start, check your internet connection (minimum 5 Mbps recommended for 1080p), refresh the player, or adjust quality settings inside the player gear menu.</p>
      <h2>Need Direct Support?</h2>
      <p>Email our Bangladesh viewer support desk at <strong>support@tihd.tv</strong> with your account email and issue details.</p>
    `,
    description_bn: `
      <h2>সমর্থিত ব্রাউজার ও ডিভাইস</h2>
      <ul>
        <li><strong>ওয়েব:</strong> উইন্ডোজ, ম্যাক ও লিনাক্সে আধুনিক Chrome, Firefox, Safari ও Edge ব্রাউজার।</li>
        <li><strong>মোবাইল ও ট্যাবলেট:</strong> অ্যান্ড্রয়েড ও আইওএস ডিভাইস।</li>
        <li><strong>স্মার্ট টিভি:</strong> অ্যান্ড্রয়েড টিভি ও আধুনিক টিভি ব্রাউজার।</li>
      </ul>
      <h2>প্লেব্যাক সহায়তা</h2>
      <p>ভিডিও বাফারিং হলে ইন্টারনেট সংযোগ পরীক্ষা করুন (১০৮০পি-র জন্য ন্যূনতম ৫ এমবিপিএস পরামর্শযোগ্য) এবং প্লেয়ারের সেটিংস থেকে মান পরিবর্তন করে দেখুন।</p>
      <h2>সরাসরি যোগাযোগ</h2>
      <p>যেকোনো সহায়তার জন্য ইমেইল করুন: <strong>support@tihd.tv</strong>।</p>
    `,
  },
];

const SHOWCASE_FAQS = [
  {
    id: 'faq-1',
    question: 'What is tihd.tv?',
    answer: '<p>tihd.tv is a dedicated Islamic, educational, and family-safe OTT platform featuring curated series, documentaries, children’s stories, and 24/7 live sacred broadcasts.</p>',
  },
  {
    id: 'faq-2',
    question: 'How can I pay for a VIP membership in Bangladesh?',
    answer: '<p>All paid subscriptions and Pay-Per-View premieres are priced in Bangladeshi Taka (BDT) and processed securely via SSLCOMMERZ (bKash, Nagad, Rocket, and local/international cards).</p>',
  },
  {
    id: 'faq-3',
    question: 'Can I create separate profiles for my children?',
    answer: '<p>Yes. Depending on your plan, you can create up to 3–4 viewer profiles, including dedicated Kids Profiles with age-appropriate filtering and parental PIN controls.</p>',
  },
  {
    id: 'faq-4',
    question: 'Can I cancel my subscription anytime?',
    answer: '<p>Yes. You can manage or cancel your subscription at any time from Account → Billing with zero cancellation penalties.</p>',
  },
];

const SHOWCASE_FREE_USER = {
  ...SHOWCASE_USER,
  id: 102,
  name: 'Amina Rahman',
  first_name: 'Amina',
  last_name: 'Rahman',
  email: 'free.viewer@tihd.tv',
  is_subscribe: 0,
};

const SHOWCASE_FREE_SUBSCRIPTION = {
  has_active_subscription: false,
  plan_id: null,
  plan_name: null,
  status: 'none',
  expires_at: null,
  auto_renew: false,
};

function getShowcaseTier(): 'vip' | 'free' {
  if (typeof window === 'undefined') return 'vip';
  try {
    return window.localStorage.getItem('tihd_showcase_tier') === 'free' ? 'free' : 'vip';
  } catch {
    return 'vip';
  }
}

function hasShowcaseToken(): boolean {
  if (typeof window === 'undefined') return false;
  try {
    return Boolean(
      window.localStorage.getItem('token') ||
        document.cookie.match(/(?:^|;\s*)noor_token=([^;]+)/)?.[1]
    );
  } catch {
    return false;
  }
}

export function getShowcaseResponse(endpoint: string, options: { method?: string; body?: string | FormData | null } = {}): unknown {
  const [rawPath, rawQuery = ''] = endpoint.split('?');
  const path = rawPath.startsWith('/') ? rawPath : `/${rawPath}`;
  const query = new URLSearchParams(rawQuery);
  const method = (options.method || 'GET').toUpperCase();

  // Auth & Profile
  if (path === '/login' || path === '/register') {
    let email = '';
    if (typeof options.body === 'string') {
      try {
        const parsed = JSON.parse(options.body) as { email?: string; email_or_username?: string };
        email = String(parsed.email || parsed.email_or_username || '').toLowerCase();
      } catch {
        // Ignore parse errors
      }
    }
    const isFree = email.includes('free');
    if (typeof window !== 'undefined') {
      try {
        window.localStorage.setItem('tihd_showcase_tier', isFree ? 'free' : 'vip');
      } catch {
        // Ignore storage errors
      }
    }
    const activeUser = isFree ? SHOWCASE_FREE_USER : SHOWCASE_USER;
    return {
      status: true,
      message: 'Signed in to showcase account',
      data: { ...activeUser, api_token: 'showcase-demo-token' },
      api_token: 'showcase-demo-token',
    };
  }
  if (path === '/logout') {
    if (typeof window !== 'undefined') {
      try {
        window.localStorage.removeItem('tihd_showcase_tier');
      } catch {
        // Ignore storage errors
      }
    }
    return { status: true, message: 'Signed out' };
  }
  if (path === '/v3/profile-details' || path === '/profile-details') {
    if (!hasShowcaseToken()) return null;
    return getShowcaseTier() === 'free' ? SHOWCASE_FREE_USER : SHOWCASE_USER;
  }
  if (path === '/v3/subscription/user-subscription-status' || path === '/subscription/user-subscription-status') {
    if (!hasShowcaseToken()) return null;
    return getShowcaseTier() === 'free' ? SHOWCASE_FREE_SUBSCRIPTION : SHOWCASE_SUBSCRIPTION;
  }
  if (path === '/v3/user-multi-profile/list' || path === '/user-multi-profile/list') {
    return [
      { id: 1, name: 'Tariq', is_child_profile: 0, avatar: '' },
      { id: 2, name: 'Amina (Kids)', is_child_profile: 1, avatar: '' },
    ];
  }

  // Homepage & Config
  if (path === '/v3/homepage-config') return { data: HOMEPAGE_CONFIG };
  if (path === '/v3/banner-data') {
    return SHOWCASE_MOVIES.slice(0, 3).map((m, idx) => ({ ...m, banner_id: idx + 1 }));
  }
  if (path === '/v3/dashboard-detail-data' || path === '/v3/dashboard-detail') {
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
  if (path === '/v3/content-details') {
    const id = query.get('id') || '';
    const type = query.get('type') || 'movie';
    const byType =
      type === 'tvshow'
        ? SHOWCASE_TVSHOWS
        : type === 'video'
          ? SHOWCASE_VIDEOS
          : type === 'episode'
            ? SHOWCASE_EPISODES
            : type === 'livetv' || type === 'live'
              ? SHOWCASE_LIVE_CHANNELS
              : SHOWCASE_MOVIES;
    const allItems = [
      ...byType,
      ...SHOWCASE_MOVIES,
      ...SHOWCASE_TVSHOWS,
      ...SHOWCASE_VIDEOS,
      ...SHOWCASE_EPISODES,
      ...SHOWCASE_LIVE_CHANNELS,
    ] as Array<Record<string, unknown>>;
    const found =
      allItems.find((entry) => String(entry.id) === String(id)) ||
      (byType[0] as Record<string, unknown>);
    const genresList = Array.isArray(found.genre_data)
      ? (found.genre_data as string[])
      : ['Islamic Heritage'];
    const relatedPool = (
      type === 'tvshow' ? SHOWCASE_TVSHOWS : type === 'video' ? SHOWCASE_VIDEOS : SHOWCASE_MOVIES
    ).filter((entry) => String(entry.id) !== String(found.id));
    const streamUrl =
      (typeof found.video_url_input === 'string' && found.video_url_input) ||
      (typeof found.trailer_url === 'string' && found.trailer_url) ||
      '/showcase/highlight-andalus.mp4';
    return {
      ...found,
      type: found.type || type,
      genres: genresList.map((name, idx) => ({ id: idx + 1, name })),
      casts: [
        { id: 1, name: 'Mahmudul Hasan', role: 'Lead Actor' },
        { id: 2, name: 'Nusrat Jahan', role: 'Cast' },
      ],
      directors: [{ id: 3, name: 'Dr. Omar Farooq', role: 'Director' }],
      more_items: relatedPool.slice(0, 8),
      suggested_content: relatedPool.slice(0, 8),
      ...(type === 'tvshow' || found.type === 'tvshow'
        ? {
            tvShowLinks: [
              {
                id: 'season-1',
                season_id: 'season-1',
                name: 'Season 1',
                season_number: 1,
                total_episodes: SHOWCASE_EPISODES.length,
                episodes: SHOWCASE_EPISODES.map((ep, i) => ({
                  ...ep,
                  episode_number: ep.episode_number ?? i + 1,
                  poster_image: ep.poster_image || found.poster_image,
                })),
              },
            ],
            episodes: SHOWCASE_EPISODES,
          }
        : {}),
      video_qualities: [
        { quality: '1080p', url: streamUrl, url_type: 'Local' },
        { quality: '720p', url: '/fixtures/sample-playback.mp4', url_type: 'Local' },
      ],
      is_watchlist: false,
    };
  }
  if (path === '/v3/video-details') {
    const id = query.get('video_id') || query.get('id') || 'vid-1';
    const video =
      [...SHOWCASE_VIDEOS, ...SHOWCASE_EPISODES, ...SHOWCASE_MOVIES].find(
        (v) => String(v.id) === String(id)
      ) || SHOWCASE_VIDEOS[0];
    return {
      ...video,
      type: 'video',
      genres: ((video as { genre_data?: string[] }).genre_data || ['Waz & Bayan']).map((name, idx) => ({ id: idx + 1, name })),
      more_items: SHOWCASE_VIDEOS.filter((v) => v.id !== video.id),
      is_watchlist: false,
    };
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
    return SHOWCASE_PAGES;
  }
  if (path.startsWith('/v3/pages/')) {
    const slug = decodeURIComponent(path.replace('/v3/pages/', ''));
    return SHOWCASE_PAGES.find((p) => p.slug === slug) || null;
  }
  if (path === '/v3/faqs') {
    return SHOWCASE_FAQS;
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

  // Playback authorization / details / session / analytics
  if (path === '/v3/playback/details') {
    let bodyId = query.get('id') || '';
    if (typeof options.body === 'string' && options.body.trim().startsWith('{')) {
      try {
        const parsed = JSON.parse(options.body) as { id?: string | number };
        if (parsed.id !== undefined) bodyId = String(parsed.id);
      } catch {
        // ignore malformed body
      }
    }
    const allPlayable = [
      ...SHOWCASE_MOVIES,
      ...SHOWCASE_TVSHOWS,
      ...SHOWCASE_VIDEOS,
      ...SHOWCASE_EPISODES,
      ...SHOWCASE_LIVE_CHANNELS,
    ] as Array<Record<string, unknown>>;
    const matched = allPlayable.find((x) => String(x.id) === String(bodyId)) || SHOWCASE_MOVIES[0];
    const primaryUrl =
      (typeof matched.video_url_input === 'string' && matched.video_url_input) ||
      (typeof matched.trailer_url === 'string' && matched.trailer_url) ||
      '/showcase/highlight-andalus.mp4';
    return {
      video_qualities: [
        { quality: '1080p', url: primaryUrl, url_type: 'Local' },
        { quality: '720p', url: '/fixtures/sample-playback.mp4', url_type: 'Local' },
      ],
      playback_session: {
        id: `showcase-session-${bodyId || '1'}`,
        media_version: 'v1-showcase',
      },
      media_version: 'v1-showcase',
      subtitles: [],
    };
  }
  if (path === '/v3/playback/authorize') {
    const contentId = query.get('content_id') || 'movie-1';
    const item = [...SHOWCASE_MOVIES, ...SHOWCASE_VIDEOS, ...SHOWCASE_EPISODES].find((x) => x.id === contentId) || SHOWCASE_MOVIES[0];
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
