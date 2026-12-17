import {
  AuthResponse,
  LoginResponse,
  ContentDetails,
  DrmConfig,
  LiveChannel,
  LiveTvPlaybackDetails,
  MediaItem,
  Plan,
  PriceCalculation,
  SubscriptionStatus,
  TrialEligibility,
  TrialEnrollment,
  User,
  BlogQueryParams,
  BlogListResponse,
  BlogDetailResponse,
  BlogCategory,
  UserMultiProfile,
  BillingHistoryResponse,
  CastDetails,
  Episode,
  LiveCategory,
  SearchDataResult,
  DashboardData,
  NotificationItem,
  SeoMetadata,
  PaymentMethodsData,
  AppConfiguration,
  ReviewItem,
  ReviewListResponse,
  SeasonItem,
  LocalizedGenre,
  VideoQuality,
  PlaybackSession,
  SubtitleTrack,
  LiveTvScheduleItem,
} from '@/types';
import axios from 'axios';
import { apiHttpClient, ApiRequestError, sessionHttpClient } from '@/lib/http/api-client';
import { getShowcaseResponse, isShowcaseMode } from '@/lib/showcase-data';

interface ApiRequestOptions {
  method?: string;
  body?: string | FormData | null;
  headers?: HeadersInit;
  signal?: AbortSignal;
  locale?: string;
}

export interface HomepageConfig {
  sections: Array<{
    key: string;
    enabled: boolean;
    title: string;
    title_bn: string;
    /** Empty means the row is available in every supported visitor language. */
    target_languages?: Array<'en' | 'bn'>;
    content_ids: string[] | null;
    items?: unknown[];
    more_href?: string;
    ranked?: boolean;
  }>;
  premium_card: { enabled: boolean; title: string; description: string; image_url: string; cta: string; url: string };
  latest_movies: MediaItem[];
}

export function normalizeMediaItem(raw: unknown): MediaItem {
  if (!raw || typeof raw !== 'object') {
    return {
      id: '',
      name: 'Untitled',
      title: 'Untitled',
      type: 'movie',
      access: 'free',
    };
  }
  const r = raw as Record<string, unknown>;
  const details = (r.details && typeof r.details === 'object' ? r.details : {}) as Record<string, unknown>;
  const genres = details.genres || r.genres || r.genre_data || [];
  const genreList = Array.isArray(genres)
    ? genres.map((g: unknown) => (typeof g === 'string' ? g : (g && typeof g === 'object' && 'name' in g ? String((g as { name: unknown }).name) : '')))
    : [];

  const rawType = (details.type || r.type || 'movie') as string;
  const validTypes = ['movie', 'tvshow', 'episode', 'video', 'livetv'] as const;
  const resolvedType = validTypes.includes(rawType as (typeof validTypes)[number])
    ? (rawType as (typeof validTypes)[number])
    : 'movie';

  const rawAccess = (details.access || r.movie_access || r.access || 'free') as string;
  const validAccess = ['free', 'paid', 'unlock'] as const;
  const resolvedAccess = validAccess.includes(rawAccess as (typeof validAccess)[number])
    ? (rawAccess as (typeof validAccess)[number])
    : 'free';

  return {
    id: (details.id as number | string) || (r.id as number | string) || (r.type_id as number | string) || '',
    name: (details.name as string) || (r.name as string) || (r.title as string) || 'Untitled',
    title: (details.name as string) || (r.name as string) || (r.title as string) || 'Untitled',
    name_bn: (details.name_bn as string) || (r.name_bn as string) || undefined,
    name_en: (details.name_en as string) || (r.name_en as string) || undefined,
    type: resolvedType,
    description: (details.description as string) || (r.description as string) || (r.short_desc as string) || '',
    description_bn: (details.description_bn as string) || (r.description_bn as string) || undefined,
    description_en: (details.description_en as string) || (r.description_en as string) || undefined,
    poster_image: (r.poster_image as string) || (r.poster_url as string) || (r.thumbnail_image as string) || (r.poster_tv_image as string),
    thumbnail_image: (r.poster_tv_image as string) || (r.thumbnail_image as string) || (r.poster_image as string),
    banner_image: (r.banner_image as string) || (r.file_url as string) || undefined,
    duration: (details.duration as string) || (r.duration as string) || '',
    release_year: details.release_date
      ? String(details.release_date).substring(0, 4)
      : r.release_date
      ? String(r.release_date).substring(0, 4)
      : (r.release_year as string | number | undefined),
    imdb_rating: (details.imdb_rating as string | number) || (r.imdb_rating as string | number) || (r.rating as string | number),
    access: resolvedAccess,
    genres: genreList,
    genre_data: genreList,
    has_content_access: Boolean(details.has_content_access ?? r.has_content_access),
    is_watchlist: Boolean(details.is_in_watchlist ?? r.is_watch_list ?? r.is_watchlist),
    blurhash: (r.blurhash as string) || (details.blurhash as string) || undefined,
    video_url_input: (details.video_url_input as string) || (r.video_url_input as string) || undefined,
    trailer_url: (details.trailer_url as string) || (r.trailer_url as string) || undefined,
  };
}

class ApiClient {
  private currentLocale: string = 'bn';

  public setLocale(locale: string) {
    this.currentLocale = locale;
  }

  public getLocale(): string {
    if (typeof window !== 'undefined') {
      try {
        const stored = localStorage.getItem('noor_locale');
        if (stored) return stored;
      } catch {
        // ignore
      }
    }
    return this.currentLocale;
  }

  private getToken(): string | null {
    if (typeof window === 'undefined') return null;
    try {
      localStorage.removeItem('token');
      document.cookie = 'noor_token=; path=/; max-age=0; SameSite=Lax';
      return null;
    } catch {
      return null;
    }
  }

  public getBearerToken(): string | null {
    return this.getToken();
  }

  public setToken(token: string) {
    if (typeof window !== 'undefined') {
      try {
        void token;
        localStorage.removeItem('token');
        document.cookie = 'noor_token=; path=/; max-age=0; SameSite=Lax';
      } catch {
        // ignore storage errors
      }
    }
  }

  public removeToken() {
    if (typeof window !== 'undefined') {
      try {
        localStorage.removeItem('token');
        localStorage.removeItem('user');
        document.cookie = 'noor_token=; path=/; max-age=0; SameSite=Lax';
        void sessionHttpClient.delete('/api/auth/session').catch(() => undefined);
      } catch {
        // ignore
      }
    }
  }

  private async request<T>(endpoint: string, options: ApiRequestOptions = {}): Promise<T> {
    if (isShowcaseMode()) {
      return getShowcaseResponse(endpoint, options) as T;
    }

    const token = this.getToken();
    const locale = options.locale ?? this.getLocale();
    const isFormData = typeof FormData !== 'undefined' && options.body instanceof FormData;
    const headers = Object.fromEntries(new Headers(options.headers).entries());
    headers.Accept = 'application/json';
    headers['app-locale'] = locale;
    headers['Accept-Language'] = locale;
    if (isFormData) delete headers['Content-Type'];
    else headers['Content-Type'] ??= 'application/json';
    if (token) headers.Authorization = `Bearer ${token}`;

    let data: unknown;
    try {
      const response = await apiHttpClient.request<unknown>({
        url: endpoint,
        method: options.method || 'GET',
        data: options.body,
        headers,
        signal: options.signal,
      });
      data = response.data;
    } catch (error: unknown) {
      if (axios.isAxiosError(error)) {
        const status = error.response?.status;
        if (status === 401) this.removeToken();
        const responseData = error.response?.data as { message?: unknown; error?: unknown } | undefined;
        const message =
          (typeof responseData?.message === 'string' && responseData.message) ||
          (typeof responseData?.error === 'string' && responseData.error) ||
          (status ? `Request failed with status ${status}` : error.message || 'Network request failed');
        throw new ApiRequestError(message, status, error.code);
      }
      throw error;
    }

    // If backend returns { status: false, message: '...' }
    if (data && typeof data === 'object' && 'status' in data && data.status === false) {
      const message = 'message' in data && typeof data.message === 'string' ? data.message : 'Operation failed';
      throw new ApiRequestError(message);
    }

    // Check for standard API response format { status: true, data: ... }
    if (data && typeof data === 'object' && 'data' in data && 'status' in data) {
      const inner = data.data as Record<string, unknown> | null;
      if (inner && typeof inner === 'object' && 'status' in inner && inner.status === false) {
        throw new ApiRequestError(typeof inner.message === 'string' ? inner.message : 'Resource not found');
      }
      return data.data as T;
    }

    return data as T;
  }

  // ── Authentication & Account ───────────────────────────────────────────────
  async login(credentials: { email_or_username?: string; email?: string; password?: string }): Promise<LoginResponse> {
    const payload = {
      username: credentials.email_or_username || credentials.email,
      email: credentials.email,
      password: credentials.password,
    };
    const res = await this.request<LoginResponse>('/login', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    const dataObj = res?.data as { api_token?: string; token?: string } | undefined;
    const token = res?.api_token || res?.token || dataObj?.api_token || dataObj?.token;
    if (token) {
      this.setToken(token);
      if (typeof window !== 'undefined') {
        localStorage.setItem('user', JSON.stringify(res));
      }
    }
    return res;
  }

  async register(data: { name: string; email: string; mobile?: string; password?: string }): Promise<AuthResponse & { api_token?: string; token?: string; data?: { api_token?: string; token?: string } }> {
    const trimmedName = (data.name || '').trim();
    const parts = trimmedName.split(/\s+/).filter(Boolean);
    const first_name = parts[0] || 'Member';
    const last_name = parts.slice(1).join(' ') || first_name;
    const payload = {
      ...data,
      first_name,
      last_name,
      mobile: (data.mobile || '').trim(),
      confirm_password: data.password,
    };
    const res = await this.request<AuthResponse & { api_token?: string; token?: string; data?: { api_token?: string; token?: string } }>('/register', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    const dataObj = res?.data as { api_token?: string; token?: string } | undefined;
    const token = res?.api_token || res?.token || dataObj?.api_token || dataObj?.token;
    if (token) {
      this.setToken(token);
      if (typeof window !== 'undefined') {
        localStorage.setItem('user', JSON.stringify(res));
      }
    }
    return res;
  }

  async logout(): Promise<void> {
    try {
      await this.request('/logout');
    } catch {
      // Ignore network failures on logout
    } finally {
      this.removeToken();
    }
  }

  async getProfile(): Promise<User> {
    return this.request<User>('/v3/profile-details');
  }

  async updateProfile(data: Record<string, unknown> | FormData): Promise<{ message?: string; user?: User }> {
    const isFormData = typeof FormData !== 'undefined' && data instanceof FormData;
    return this.request<{ message?: string; user?: User }>('/update-profile', {
      method: 'POST',
      body: isFormData ? data : JSON.stringify(data),
    });
  }

  async changePassword(data: { old_password: string; new_password: string }): Promise<{ message?: string }> {
    return this.request<{ message?: string }>('/change-password', {
      method: 'POST',
      body: JSON.stringify(data),
    });
  }

  async updateParentalLock(enabled: boolean, pin?: string): Promise<{ message?: string }> {
    return this.request<{ message?: string }>('/update-parental-lock', {
      method: 'POST',
      body: JSON.stringify({ is_parental_lock_enable: enabled ? 1 : 0, pin }),
    });
  }

  // ── Multi Profiles ─────────────────────────────────────────────────────────
  async getProfiles(): Promise<UserMultiProfile[]> {
    return this.request<UserMultiProfile[]>('/user-profile-list');
  }

  async createProfile(data: { name: string; is_child?: boolean; avatar?: string }): Promise<UserMultiProfile> {
    return this.request<UserMultiProfile>('/save-userprofile', {
      method: 'POST',
      body: JSON.stringify(data),
    });
  }

  async deleteProfile(profileId: string | number): Promise<{ message?: string }> {
    return this.request<{ message?: string }>('/delete-userprofile', {
      method: 'POST',
      body: JSON.stringify({ id: profileId }),
    });
  }

  async selectProfile(profileId: string | number, pin?: string | string[]): Promise<{ message?: string; profile?: UserMultiProfile; data?: UserMultiProfile[] }> {
    return this.request<{ message?: string; profile?: UserMultiProfile; data?: UserMultiProfile[] }>(`/select-userprofile/${profileId}`, {
      method: 'POST',
      body: pin ? JSON.stringify({ pin: Array.isArray(pin) ? pin : pin.split('') }) : undefined,
    });
  }

  // ── Account & Devices ─────────────────────────────────────────────────────
  async getAccountSettings(): Promise<Record<string, unknown>> {
    return this.request<Record<string, unknown>>('/account-setting');
  }

  async logoutDevice(deviceId: string | number): Promise<{ message?: string; status?: boolean }> {
    return this.request<{ message?: string; status?: boolean }>(`/device-logout?id=${deviceId}`);
  }

  async logoutAllDevices(): Promise<{ message?: string; status?: boolean }> {
    return this.request<{ message?: string; status?: boolean }>('/logout-all');
  }

  async deleteAccount(): Promise<{ message?: string; status?: boolean }> {
    return this.request<{ message?: string; status?: boolean }>('/delete-account', { method: 'POST' });
  }

  async getPrivacyRequests(): Promise<{ data?: Array<{ id: string; request_type: string; status: string; customer_note?: string | null; created_at: string; resolution_summary?: string | null }> }> {
    return this.request<{ data?: Array<{ id: string; request_type: string; status: string; customer_note?: string | null; created_at: string; resolution_summary?: string | null }> }>('/me/privacy-requests');
  }

  async createPrivacyRequest(input: { request_type: 'access_export' | 'account_deletion'; customer_note?: string }): Promise<{ data?: { id: string; status: string } }> {
    return this.request<{ data?: { id: string; status: string } }>('/me/privacy-requests', { method: 'POST', body: JSON.stringify(input) });
  }

  // ── Billing & Invoices ────────────────────────────────────────────────────
  async getBillingHistory(): Promise<BillingHistoryResponse> {
    return this.request<BillingHistoryResponse>('/v3/user/billing-history');
  }

  // ── Notifications ─────────────────────────────────────────────────────────
  async getNotifications(markRead: boolean = false): Promise<{ data?: NotificationItem[]; notifications?: NotificationItem[]; notification_data?: NotificationItem[]; [key: string]: unknown }> {
    return this.request<{ data?: NotificationItem[]; notifications?: NotificationItem[]; notification_data?: NotificationItem[]; [key: string]: unknown }>(`/notification-list${markRead ? '?type=mark_as_read' : ''}`);
  }

  async markNotificationRead(id: string | number): Promise<{ message?: string }> {
    return this.request<{ message?: string }>(`/notification/${encodeURIComponent(String(id))}/mark-read`, {
      method: 'POST',
      body: JSON.stringify({}),
    });
  }

  async markAllNotificationsRead(): Promise<{ message?: string }> {
    return this.request<{ message?: string }>('/notification-mark-all-read', {
      method: 'POST',
      body: JSON.stringify({}),
    });
  }

  async deleteNotification(id: string | number): Promise<{ message?: string }> {
    return this.request<{ message?: string }>('/v3/delete-notification', {
      method: 'POST',
      body: JSON.stringify({ id }),
    });
  }

  // ── Cast & Crew ───────────────────────────────────────────────────────────
  async getCastDetails(id: number | string, type: string = 'actor'): Promise<CastDetails> {
    return this.request<CastDetails>(`/v3/cast-details?id=${id}&type=${type}`);
  }

  async getVideos(page: number = 1, perPage: number = 10): Promise<{ data?: MediaItem[]; current_page?: number; last_page?: number }> {
    return this.request<{ data?: MediaItem[]; current_page?: number; last_page?: number }>(`/v3/video-list?page=${page}&per_page=${perPage}`);
  }

  // ── Blog & Articles ────────────────────────────────────────────────────────
  async getBlogs(params: BlogQueryParams = {}, locale?: string): Promise<BlogListResponse> {
    const q = new URLSearchParams();
    if (params.page) q.append('page', params.page.toString());
    if (params.per_page) q.append('per_page', params.per_page.toString());
    if (params.category && params.category !== 'all') q.append('category', params.category);
    if (params.search) q.append('search', params.search);
    if (params.featured) q.append('featured', '1');
    if (params.tag) q.append('tag', params.tag);

    const query = q.toString() ? `?${q.toString()}` : '';
    return this.request<BlogListResponse>(`/v3/blogs${query}`, { locale });
  }

  async getBlogPost(slugOrId: string | number, locale?: string): Promise<BlogDetailResponse> {
    return this.request<BlogDetailResponse>(`/v3/blogs/${slugOrId}`, { locale });
  }

  async getBlogCategories(locale?: string): Promise<BlogCategory[]> {
    return this.request<BlogCategory[]>('/v3/blog-categories', { locale });
  }

  // ── Discovery & Catalog ───────────────────────────────────────────────────
  async getBannerData(bannerFor: string = 'home', signal?: AbortSignal, locale?: string): Promise<MediaItem[]> {
    const res = await this.request<{ slider?: unknown[]; [key: string]: unknown } | unknown[]>(
      `/v3/banner-data?banner_for=${encodeURIComponent(bannerFor)}`,
      { signal, locale }
    );
    const items = (res && !Array.isArray(res) && Array.isArray((res as { slider?: unknown[] }).slider))
      ? (res as { slider: unknown[] }).slider
      : (Array.isArray(res) ? res : []);
    const seen = new Set<string>();

    return items.flatMap((rawItem, index) => {
      const item = normalizeMediaItem(rawItem);
      const banner = rawItem && typeof rawItem === 'object'
        ? rawItem as Record<string, unknown>
        : {};
      // Banner rows are campaigns in their own right. Multiple active banners
      // may intentionally point to the same catalog title, so dedupe by the
      // banner record ID rather than the linked content ID normalized above.
      const bannerId =
        rawItem && typeof rawItem === 'object' && 'id' in rawItem
          ? String((rawItem as { id?: unknown }).id ?? '').trim()
          : '';
      const identity = bannerId ? `banner:${bannerId}` : `banner-row:${index}`;
      if (seen.has(identity)) return [];
      seen.add(identity);
      return [{
        ...item,
        name: typeof banner.name === 'string' && banner.name ? banner.name : item.name,
        title: typeof banner.title === 'string' && banner.title ? banner.title : item.title,
        name_en: typeof banner.name_en === 'string' && banner.name_en ? banner.name_en : item.name_en,
        name_bn: typeof banner.name_bn === 'string' && banner.name_bn ? banner.name_bn : item.name_bn,
        banner_id: bannerId || undefined,
      }];
    });
  }

  async getHomepageConfig(signal?: AbortSignal, locale?: string): Promise<HomepageConfig> {
    const response = await this.request<{ data: HomepageConfig }>('/v3/homepage-config', { signal, locale });
    return response.data;
  }

  async getDashboard(signal?: AbortSignal, locale?: string): Promise<{ data?: DashboardData } & DashboardData> {
    return this.request<{ data?: DashboardData } & DashboardData>('/v3/dashboard-detail', { signal, locale });
  }

  async getDashboardDetailData(page: number = 1): Promise<DashboardData> {
    return this.request<DashboardData>(`/v3/dashboard-detail-data?page=${page}`);
  }

  async getMovies(params: { page?: number; genre_id?: number; search?: string } = {}, signal?: AbortSignal, locale?: string): Promise<{ data?: MediaItem[]; [key: string]: unknown } | MediaItem[]> {
    const q = new URLSearchParams();
    if (params.page) q.append('page', params.page.toString());
    if (params.genre_id) q.append('genre_id', params.genre_id.toString());
    if (params.search) q.append('search', params.search);
    return this.request<{ data?: MediaItem[]; [key: string]: unknown } | MediaItem[]>(`/v3/movie-list?${q.toString()}`, { signal, locale });
  }

  async getTvShows(params: {
    page?: number;
    cursor?: string | null;
    per_page?: number;
    genre_id?: number;
    search?: string;
  } = {}, signal?: AbortSignal, locale?: string): Promise<{
    data?: MediaItem[];
    has_more?: boolean;
    hasMore?: boolean;
    next_cursor?: string | null;
    [key: string]: unknown;
  } | MediaItem[]> {
    const q = new URLSearchParams();
    if (params.cursor) q.append('cursor', params.cursor);
    else if (params.page) q.append('page', params.page.toString());
    if (params.genre_id) q.append('genre_id', params.genre_id.toString());
    if (params.search) q.append('search', params.search);
    if (params.per_page) q.append('per_page', params.per_page.toString());
    else q.append('per_page', '12');
    return this.request<{
      data?: MediaItem[];
      has_more?: boolean;
      hasMore?: boolean;
      next_cursor?: string | null;
      [key: string]: unknown;
    } | MediaItem[]>(`/v3/tvshow-list?${q.toString()}`, { signal, locale });
  }

  async getContentDetails(id: number | string, type: 'movie' | 'tvshow' | 'episode' | 'video', signal?: AbortSignal): Promise<ContentDetails> {
    const raw = await this.request<Record<string, unknown>>(`/v3/content-details?id=${encodeURIComponent(String(id))}&type=${type}`, { signal });
    if (!raw || raw.status === false) {
      throw new Error('Content not found');
    }
    const details = (raw?.details as Record<string, unknown>) || raw;
    if (!details.name && !raw.name) {
      throw new Error('Content not found');
    }
    const more = ((raw?.suggested_content || raw?.more_items || []) as unknown[]).map(normalizeMediaItem);
    const casts = ((raw?.actors || raw?.casts || []) as Array<Record<string, unknown>>);
    const directors = ((raw?.directors || []) as Array<Record<string, unknown>>);
    const rawGenres = details.genres || raw?.genre_data || [];
    const genreData = Array.isArray(rawGenres)
      ? rawGenres
          .map((genre) => (typeof genre === 'string' ? genre : genre && typeof genre === 'object' && 'name' in genre ? String((genre as { name: unknown }).name) : ''))
          .filter(Boolean)
      : typeof rawGenres === 'string'
        ? rawGenres.split(',').map((genre) => genre.trim()).filter(Boolean)
        : [];
    const genreItems: LocalizedGenre[] = Array.isArray(rawGenres)
      ? (rawGenres as unknown[]).reduce<LocalizedGenre[]>((items, genre, index) => {
          if (typeof genre === 'string') {
            items.push({ id: genre, name: genre });
            return items;
          }
          if (!genre || typeof genre !== 'object') return items;
          const item = genre as Record<string, unknown>;
          const name = typeof item.name === 'string' ? item.name : '';
          if (!name) return items;
          items.push({
            id: (item.id as string | number) || `${name}-${index}`,
            name,
            name_bn: typeof item.name_bn === 'string' ? item.name_bn : undefined,
            name_en: typeof item.name_en === 'string' ? item.name_en : undefined,
          });
          return items;
        }, [])
      : genreData.map((name) => ({ id: name, name, name_en: name }));
    const rawSeasons = raw?.tvShowLinks || raw?.seasons || details.season_data || [];
    const seasons = Array.isArray(rawSeasons)
      ? rawSeasons
          .filter((season): season is Record<string, unknown> => Boolean(season) && typeof season === 'object')
          .map((season, index) => ({
            id: (season.season_id as string | number) || (season.id as string | number) || String(index + 1),
            name: String(season.name || ''),
            season_number: typeof season.season_number === 'number'
              ? season.season_number
              : typeof season.season_index === 'number'
                ? season.season_index
                : undefined,
            total_episodes: typeof season.total_episodes === 'number' ? season.total_episodes : undefined,
            episodes: Array.isArray(season.episodes) ? season.episodes as SeasonItem['episodes'] : [],
          }))
      : [];

    const seoRaw = (raw?.seo as Record<string, unknown>) || (details?.seo as Record<string, unknown>) || {};
    const seoObj: SeoMetadata = {
      meta_title: (seoRaw.meta_title as string) || (details.meta_title as string) || undefined,
      meta_description: (seoRaw.meta_description as string) || (details.meta_description as string) || undefined,
      meta_keywords: (seoRaw.meta_keywords as string[] | string) || (details.meta_keywords as string[] | string) || undefined,
      seo_image: (seoRaw.seo_image as string) || (details.seo_image as string) || null,
      canonical_url: (seoRaw.canonical_url as string) || (details.canonical_url as string) || null,
      google_site_verification: (seoRaw.google_site_verification as string) || (details.google_site_verification as string) || null,
    };

    const reviewRaw = (raw?.review as Record<string, unknown>) || (details?.review as Record<string, unknown>) || {};
    const reviewData: ReviewListResponse = {
      total_reviews: typeof reviewRaw.total_reviews === 'number' ? reviewRaw.total_reviews : 0,
      my_review: (reviewRaw.my_review as ReviewItem) || null,
      other_reviews: Array.isArray(reviewRaw.other_reviews) ? (reviewRaw.other_reviews as ReviewItem[]) : [],
    };

    return {
      id: (raw?.id as string | number) || (details?.id as string | number) || id,
      name: String(details.name || raw?.name),
      name_bn: (details.name_bn as string) || (raw?.name_bn as string) || undefined,
      name_en: (details.name_en as string) || (raw?.name_en as string) || undefined,
      type: String(details.type || raw?.type || type),
      description: String(details.description || raw?.description || ''),
      description_bn: (details.description_bn as string) || (raw?.description_bn as string) || undefined,
      description_en: (details.description_en as string) || (raw?.description_en as string) || undefined,
      poster_image: String(details.poster_image || raw?.poster_image || ''),
      thumbnail_image: String(details.thumbnail_image || raw?.thumbnail_image || ''),
      banner_image: String(details.thumbnail_image || details.poster_image || raw?.poster_image || ''),
      blurhash: (details.blurhash as string) || (raw?.blurhash as string) || undefined,
      release_year: details.release_date ? String(details.release_date).substring(0, 4) : (raw?.release_year as string | number | undefined),
      duration: String(details.duration || raw?.duration || ''),
      imdb_rating: (details.imdb_rating as string | number | undefined) || (raw?.imdb_rating as string | number | undefined) || '',
      language: String(details.language || raw?.language || ''),
      content_rating: String(details.content_rating || raw?.content_rating || ''),
      access: String(details.access || raw?.access || raw?.movie_access || 'unknown'),
      has_content_access: Boolean(details.has_content_access ?? raw?.has_content_access ?? false),
      genre_data: genreData,
      genre_items: genreItems,
      casts: casts.map((c) => ({
        id: (c.id as string | number) || '',
        name: String(c.name || ''),
        role: String(c.type || c.role || 'Cast'),
        profile_image: typeof c.profile_image === 'string' ? c.profile_image : undefined,
      })),
      directors: directors.map((d) => ({
        id: (d.id as string | number) || '',
        name: String(d.name || ''),
        role: 'Director',
        profile_image: typeof d.profile_image === 'string' ? d.profile_image : undefined,
      })),
      clips: (raw?.trailer_data as ContentDetails['clips']) || [],
      more_items: more,
      video_qualities: (raw?.video_qualities as ContentDetails['video_qualities']) || [],
      video_default_quality: (raw?.video_qualities as ContentDetails['video_qualities'])?.[0],
      subtitles: Array.isArray(details.subtitle_info || details.subtitles || details.tracks || raw?.subtitle_info || raw?.subtitles || raw?.tracks)
        ? ((details.subtitle_info || details.subtitles || details.tracks || raw?.subtitle_info || raw?.subtitles || raw?.tracks) as SubtitleTrack[])
        : [],
      seasons,
      seo: seoObj,
      meta_title: seoObj.meta_title,
      meta_description: seoObj.meta_description,
      meta_keywords: seoObj.meta_keywords,
      seo_image: seoObj.seo_image,
      canonical_url: seoObj.canonical_url,
      reviews: reviewData,
    };
  }

  async getPlaybackDetails(id: number | string, type: 'movie' | 'tvshow' | 'episode' | 'video', format: 'dash' | 'hls' = 'hls'): Promise<{ video_qualities: VideoQuality[]; playback_session?: PlaybackSession; media_version?: string; subtitles?: SubtitleTrack[]; drm?: DrmConfig }> {
    if (typeof window === 'undefined') {
      throw new Error('Playback authorization is available only in the browser.');
    }
    let profileId = window.localStorage.getItem('noor_profile_id');
    if (!profileId) {
      try {
        const profilesRes = await this.request<unknown>('/user-profile-list');
        const profilesList: Array<{ id?: number | string; is_active?: boolean; is_child_profile?: boolean | number }> =
          Array.isArray(profilesRes)
            ? profilesRes
            : Array.isArray((profilesRes as { data?: unknown[] })?.data)
              ? ((profilesRes as { data: Array<{ id?: number | string; is_active?: boolean; is_child_profile?: boolean | number }> }).data)
              : [];
        const activeProfile =
          profilesList.find((p) => Boolean(p?.is_active)) ||
          profilesList.find((p) => !p?.is_child_profile) ||
          profilesList[0];
        if (activeProfile?.id) {
          profileId = String(activeProfile.id);
          try {
            await this.selectProfile(profileId);
          } catch {
            // PIN-protected or device-restricted profile; backend playback authorization will enforce
          }
          window.localStorage.setItem('noor_profile_id', profileId);
        }
      } catch {
        // Guest or unauthenticated customer; defer access check to backend playback authorization
      }
    }
    const payload: Record<string, unknown> = { id: String(id), type };
    if (format === 'dash') payload.format = format;
    if (profileId) {
      const numericProfileId = Number(profileId);
      if (!Number.isSafeInteger(numericProfileId) || numericProfileId <= 0) {
        throw new ApiRequestError('Select a valid playback profile');
      }
      payload.profile_id = numericProfileId;
    }
    const result = await this.request<{ video_qualities?: VideoQuality[]; playback_session?: PlaybackSession; media_version?: string; subtitles?: SubtitleTrack[]; tracks?: SubtitleTrack[]; subtitle_info?: SubtitleTrack[]; drm?: DrmConfig }>('/v3/playback/details', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    const rawSubtitles = result.subtitles || result.tracks || result.subtitle_info;
    return {
      video_qualities: Array.isArray(result.video_qualities) ? result.video_qualities : [],
      playback_session: result.playback_session,
      media_version: result.media_version ?? result.playback_session?.media_version,
      subtitles: Array.isArray(rawSubtitles) ? rawSubtitles : [],
      drm: result.drm,
    };
  }

  async heartbeatPlaybackSession(sessionId: string, format: 'hls' | 'dash' = 'hls'): Promise<{ media_url?: string; drm?: DrmConfig }> {
    return this.request<{ media_url?: string; expires_at?: string; drm?: DrmConfig }>(`/v3/playback/sessions/${encodeURIComponent(sessionId)}/heartbeat`, {
      method: 'POST',
      body: JSON.stringify({ format }),
    });
  }

  async endPlaybackSession(sessionId: string): Promise<void> {
    await this.request(`/v3/playback/sessions/${encodeURIComponent(sessionId)}/end`, {
      method: 'POST',
    });
  }

  async recordPlaybackError(
    sessionId: string,
    errorCode: 'network_error' | 'decoder_error' | 'manifest_error' | 'license_error' | 'unknown_error'
  ): Promise<void> {
    await this.request('/v3/playback/diagnostics', {
      method: 'POST',
      body: JSON.stringify({ session_id: sessionId, error_code: errorCode }),
    });
  }

  async recordPlaybackEvent(
    sessionId: string,
    eventType: 'startup_failed' | 'started' | 'rebuffered' | 'quality_changed',
    durationMs?: number,
    quality?: 'auto' | '480p' | '720p' | '1080p' | '1440p' | '2160p'
  ): Promise<void> {
    await this.request('/v3/playback/diagnostics', {
      method: 'POST',
      body: JSON.stringify({
        session_id: sessionId,
        event_type: eventType,
        ...(durationMs === undefined ? {} : { duration_ms: durationMs }),
        ...(quality === undefined ? {} : { quality }),
      }),
    });
  }

  async recordVisitorAnalyticsEvent(event: {
    event_id: string;
    visitor_id: string;
    event_name: 'page_view' | 'content_view' | 'playback_started' | 'playback_progress' | 'playback_completed' | 'registration_completed' | 'subscription_completed';
    path?: string;
    content_type?: string;
    content_id?: string | number;
    playback_session_id?: string;
    progress_percent?: number;
  }): Promise<void> {
    await this.request('/v3/analytics/events', {
      method: 'POST',
      body: JSON.stringify(event),
    });
  }

  async issueAnonymousAnalyticsIdentity(currentViewerKey?: string | null): Promise<{ viewer_key: string; expires_at?: string }> {
    const res = await this.request<{ data?: { viewer_key?: string; expires_at?: string }; viewer_key?: string; expires_at?: string }>('/v3/analytics/anonymous-identity', {
      method: 'POST',
      body: JSON.stringify(currentViewerKey ? { current_viewer_key: currentViewerKey } : {}),
    });
    const viewerKey = res?.data?.viewer_key || res?.viewer_key;
    const expiresAt = res?.data?.expires_at || res?.expires_at;
    if (!viewerKey) {
      throw new Error('Anonymous viewer identity was not returned.');
    }
    return { viewer_key: viewerKey, expires_at: expiresAt };
  }

  async recordAnalyticsBatch(events: Array<{
    event_id: string;
    schema_version?: string;
    event_category: 'content' | 'playback' | 'customer' | 'search' | 'advertising' | 'operational';
    event_type: string;
    occurred_at: string;
    app_id?: 'web' | 'mobile' | 'tv' | 'admin';
    viewer_key: string;
    playback_session_id?: string | null;
    content_type?: string | null;
    content_id?: string | number | null;
    media_version?: string | null;
    position_seconds?: number | null;
    sequence_number?: number | null;
    watched_seconds?: number | null;
    buffer_ms?: number | null;
    bitrate_kbps?: number | null;
    resolution?: string | null;
    search_query?: string | null;
    search_results_count?: number | null;
    device_class?: string | null;
    metadata?: Record<string, unknown> | null;
  }>): Promise<void> {
    if (events.length === 0) return;
    await this.request('/v3/analytics/events/batch', {
      method: 'POST',
      body: JSON.stringify({ events: events.slice(0, 50) }),
    });
  }

  async getSeoSettings(): Promise<SeoMetadata> {
    return this.request<SeoMetadata>('/v3/seo-settings');
  }

  async getEpisodes(tvShowId: number | string, seasonId?: number | string, perPage?: number, signal?: AbortSignal): Promise<{ data?: Episode[]; [key: string]: unknown } | Episode[]> {
    const q = new URLSearchParams({
      tv_show_id: tvShowId.toString(),
      tvshow_id: tvShowId.toString(),
    });
    if (seasonId) q.append('season_id', seasonId.toString());
    if (perPage) q.append('per_page', perPage.toString());
    return this.request<{ data?: Episode[]; [key: string]: unknown } | Episode[]>(`/v3/episode-list?${q.toString()}`, { signal });
  }

  async getLiveTvDashboard(signal?: AbortSignal, locale?: string): Promise<{ slider: LiveChannel[]; category_data: LiveCategory[] }> {
    return this.request<{ slider: LiveChannel[]; category_data: LiveCategory[] }>('/v3/livetv-dashboard', { signal, locale });
  }

  async getLiveTvDetails(channelId: number | string): Promise<LiveTvPlaybackDetails> {
    return this.request<LiveTvPlaybackDetails>(`/v3/livetv-details?channel_id=${channelId}`);
  }

  async getLiveTvSchedules(channelId?: number | string, signal?: AbortSignal): Promise<LiveTvScheduleItem[]> {
    const query = channelId !== undefined && channelId !== '' ? `?channel_id=${encodeURIComponent(String(channelId))}` : '';
    const res = await this.request<LiveTvScheduleItem[] | { data?: LiveTvScheduleItem[] }>(`/v3/live-tv/schedules${query}`, { signal });
    if (Array.isArray(res)) return res;
    return Array.isArray(res?.data) ? res.data : [];
  }

  async search(query: string): Promise<SearchDataResult> {
    return this.request<SearchDataResult>(`/v3/get-search-data?search=${encodeURIComponent(query)}`);
  }

  // ── Watchlist & Continue Watching ─────────────────────────────────────────
  async getWatchlist(): Promise<MediaItem[]> {
    return this.request<MediaItem[]>('/v3/watch-list');
  }

  async saveWatchlist(entertainmentId: string | number, type: string): Promise<{ status: boolean; message?: string }> {
    return this.request('/save-watchlist', {
      method: 'POST',
      body: JSON.stringify({ entertainment_id: entertainmentId, type }),
    });
  }

  async removeWatchlist(entertainmentId: string | number): Promise<{ status: boolean; message?: string }> {
    return this.request('/delete-watchlist', {
      method: 'POST',
      body: JSON.stringify({ entertainment_id: entertainmentId }),
    });
  }

  async getContinueWatching(signal?: AbortSignal): Promise<MediaItem[]> {
    return this.request<MediaItem[]>('/v3/continuewatch-list', { signal });
  }

  async deleteContinueWatching(id: string | number): Promise<{ status?: boolean; message?: string }> {
    return this.request('/delete-continuewatch', {
      method: 'POST',
      body: JSON.stringify({ id }),
    });
  }

  async getGenres(signal?: AbortSignal, locale?: string): Promise<Array<{ id: string | number; name: string; name_en?: string; name_bn?: string | null; poster_image?: string | null }>> {
    const res = await this.request<{ data?: Array<{ id: string | number; name: string; name_en?: string; name_bn?: string | null; poster_image?: string | null }> } | Array<{ id: string | number; name: string; name_en?: string; name_bn?: string | null; poster_image?: string | null }>>('/genre-list', { signal, locale });
    if (Array.isArray(res)) return res;
    return Array.isArray(res?.data) ? res.data : [];
  }

  async getComingSoon(params: { type?: string; is_restricted?: number; per_page?: number } = {}, signal?: AbortSignal, locale?: string): Promise<MediaItem[]> {
    const q = new URLSearchParams();
    if (params.type) q.set('type', params.type);
    if (params.is_restricted !== undefined) q.set('is_restricted', String(params.is_restricted));
    if (params.per_page) q.set('per_page', String(params.per_page));
    const query = q.toString() ? `?${q.toString()}` : '';
    const res = await this.request<{ data?: unknown[] } | unknown[]>(`/v3/coming-soon${query}`, { signal, locale });
    const list = Array.isArray(res) ? res : (Array.isArray(res?.data) ? res.data : []);
    return list.map(normalizeMediaItem);
  }

  async saveReminder(entertainmentId: string | number, isRemind: boolean, releaseDate?: string): Promise<{ status?: boolean; message?: string }> {
    return this.request('/save-reminder', {
      method: 'POST',
      body: JSON.stringify({
        entertainment_id: entertainmentId,
        is_remind: isRemind ? 1 : 0,
        ...(releaseDate ? { release_date: releaseDate } : {}),
      }),
    });
  }

  async deleteReminder(entertainmentId: string | number): Promise<{ status?: boolean; message?: string }> {
    return this.request('/delete-reminder', {
      method: 'POST',
      body: JSON.stringify({ id: [entertainmentId] }),
    });
  }

  async saveContinueWatching(contentId: string | number, type: string, watchedTime: number, totalTime?: number): Promise<{ status: boolean; message?: string }> {
    return this.request('/save-continuewatch', {
      method: 'POST',
      body: JSON.stringify({
        entertainment_id: contentId,
        type,
        watched_time: watchedTime,
        total_time: totalTime,
      }),
    });
  }

  // ── Subscriptions & Pricing ───────────────────────────────────────────────
  async getPlans(locale?: string): Promise<Plan[]> {
    return this.request<Plan[]>('/v3/subscription/plans', { locale });
  }

  async calculatePrice(planId: string | number, couponCode?: string): Promise<PriceCalculation> {
    return this.request<PriceCalculation>('/v3/subscription/calculate-price', {
      method: 'POST',
      body: JSON.stringify({ plan_id: planId, coupon_code: couponCode }),
    });
  }

  async validateCoupon(couponCode: string, planId?: string | number): Promise<{ status: boolean; message?: string; data?: Record<string, unknown> }> {
    return this.request('/v3/coupon/validate', {
      method: 'POST',
      body: JSON.stringify({ coupon_code: couponCode, plan_id: planId }),
    });
  }

  async getSslcommerzStatus(tranId: string): Promise<{
    tran_id: string;
    purchase_type: string;
    purchase_id: number;
    amount_minor: number;
    currency: string;
    fulfilled: boolean;
    status: string;
  }> {
    return this.request<{
      tran_id: string;
      purchase_type: string;
      purchase_id: number;
      amount_minor: number;
      currency: string;
      fulfilled: boolean;
      status: string;
    }>(`/v3/payments/sslcommerz/status/${encodeURIComponent(tranId)}`);
  }

  async getTrialEligibility(planId: string | number, countryCode?: string): Promise<TrialEligibility> {
    const query = new URLSearchParams({ plan_id: String(planId) });
    if (countryCode) query.set('country_code', countryCode);
    return this.request<TrialEligibility>(`/v3/subscription/trial-eligibility?${query.toString()}`);
  }

  async createTrialEnrollment(planId: string | number, countryCode?: string): Promise<TrialEnrollment> {
    return this.request<TrialEnrollment>('/v3/subscription/trial-enrollment', {
      method: 'POST',
      body: JSON.stringify({
        plan_id: planId,
        ...(countryCode ? { country_code: countryCode } : {}),
      }),
    });
  }

  async processSubscriptionPayment(params: {
    plan_id: string | number;
    payment_method?: string;
    coupon_code?: string;
    redirect_url?: string;
    use_trial?: boolean;
    enroll_trial_only?: boolean;
    setup_intent_id?: string;
  }): Promise<{
    redirect_url?: string;
    tran_id?: string;
    session_id?: string;
    order_id?: string;
    key?: string;
    is_free?: boolean;
    is_trial?: boolean;
    trial_days?: number;
    subscription?: SubscriptionStatus['subscription'];
  }> {
    return this.request('/v3/subscription/process-payment', {
      method: 'POST',
      body: JSON.stringify(params),
    });
  }

  async verifySubscriptionPayment(params: {
    gateway: string;
    tran_id?: string;
    val_id?: string;
    session_id?: string;
    payment_id?: string;
    order_id?: string;
    signature?: string;
    reference?: string;
  }): Promise<{ status: boolean; message?: string; [key: string]: unknown }> {
    const payload = await this.request<Record<string, unknown>>('/v3/subscription/verify-payment', {
      method: 'POST',
      body: JSON.stringify({
        gateway: params.gateway,
        tran_id: params.tran_id ?? params.reference ?? params.session_id,
        val_id: params.val_id,
      }),
    });
    if (!payload?.subscription) throw new ApiRequestError('Missing verified subscription');
    return { ...payload, status: true };
  }

  async getUserSubscription(): Promise<SubscriptionStatus> {
    return this.request<SubscriptionStatus>('/v3/user/subscription');
  }

  async cancelSubscription(): Promise<{ status: boolean; message?: string }> {
    return this.request('/v3/subscription/cancel', {
      method: 'POST',
    });
  }

  async getSubscriptionInvoice(id: number | string): Promise<{ invoice_url?: string }> {
    return this.request<{ invoice_url?: string }>(`/download-payment-invoice/${encodeURIComponent(String(id))}`);
  }

  async getPayPerViewInvoice(id: number | string): Promise<{ invoice_url?: string }> {
    return this.request<{ invoice_url?: string }>(`/pay-per-view-invoice/${encodeURIComponent(String(id))}`);
  }

  // ── Pay-Per-View ──────────────────────────────────────────────────────────
  async calculatePayPerViewPrice(contentId: string | number, type: string, couponCode?: string): Promise<{
    price: number;
    total_amount: number;
    discount?: number;
    currency?: string;
    [key: string]: unknown;
  }> {
    return this.request('/v3/pay-per-view/calculate-price', {
      method: 'POST',
      body: JSON.stringify({ movie_id: contentId, type, coupon_code: couponCode }),
    });
  }

  async processPayPerViewPayment(params: {
    movie_id: string | number;
    type: string;
    payment_method: string;
    redirect_url?: string;
  }): Promise<{ redirect_url?: string; session_id?: string; order_id?: string; [key: string]: unknown }> {
    return this.request('/v3/pay-per-view/process-payment', {
      method: 'POST',
      body: JSON.stringify(params),
    });
  }

  async verifyPayPerViewPayment(gateway: string, sessionId: string, validationId?: string): Promise<{ status: boolean; message?: string; [key: string]: unknown }> {
    const payload = await this.request<Record<string, unknown>>('/v3/pay-per-view/verify-payment', {
      method: 'POST',
      body: JSON.stringify({ gateway, tran_id: sessionId, val_id: validationId }),
    });
    if (!payload?.ppv) throw new ApiRequestError('Missing verified rental');
    return { ...payload, status: true };
  }

  // ── Payment Methods & Gateways ───────────────────────────────────────────
  async getPaymentMethods(): Promise<PaymentMethodsData> {
    const res = await this.request<{ status?: boolean; data?: PaymentMethodsData }>('/v3/payment-methods');
    return res?.data || (res as unknown as PaymentMethodsData) || {};
  }

  // ── Reviews & Ratings ─────────────────────────────────────────────────────
  async saveReview(params: {
    entertainment_id: string | number;
    rating: number;
    review?: string;
  }): Promise<{ status: boolean; message?: string; data?: ReviewItem }> {
    return this.request('/save-review', {
      method: 'POST',
      body: JSON.stringify(params),
    });
  }

  async deleteReview(id: string | number): Promise<{ status: boolean; message?: string }> {
    return this.request('/delete-review', {
      method: 'POST',
      body: JSON.stringify({ id }),
    });
  }

  // ── App Settings & Static Pages ───────────────────────────────────────────
  async getAppConfiguration(): Promise<AppConfiguration> {
    return this.request<AppConfiguration>('/v3/app-configuration');
  }

  async getPages(locale?: string): Promise<Array<{ id: number | string; slug: string; name: string; name_bn?: string | null }>> {
    return this.request<Array<{ id: number | string; slug: string; name: string; name_bn?: string | null }>>('/page-list', { locale });
  }

  async getPage(slug: string, locale?: string): Promise<{ title?: string; name?: string; name_bn?: string | null; description?: string; description_bn?: string | null; content?: string; [key: string]: unknown }> {
    return this.request<{ title?: string; name?: string; name_bn?: string | null; description?: string; description_bn?: string | null; content?: string }>(`/v3/pages/${encodeURIComponent(slug)}`, { locale });
  }

  async getFaqs(locale?: string): Promise<Array<{ id: string; question: string; answer: string }>> {
    return this.request<Array<{ id: string; question: string; answer: string }>>('/v3/faqs', { locale });
  }
}

export const api = new ApiClient();
