import axios from 'axios';

function getApiBaseUrl(): string {
  if (typeof window !== 'undefined') return '/api/backend';

  const configured = process.env.INTERNAL_API_URL?.trim() || process.env.NEXT_PUBLIC_API_URL?.trim();
  if (configured) return configured;
  if (process.env.NODE_ENV !== 'production') return 'http://localhost:8000/api';
  // Defer failure until a request so static builds can import the client.
  return '';
}

export const apiHttpClient = axios.create({
  baseURL: getApiBaseUrl(),
  timeout: 20_000,
  withCredentials: typeof window !== 'undefined',
  headers: {
    Accept: 'application/json',
  },
});

apiHttpClient.interceptors.request.use(config => {
  if (!config.baseURL) throw new Error('Missing customer API URL');
  return config;
});

export const sessionHttpClient = axios.create({
  timeout: 5_000,
  withCredentials: true,
});

export class ApiRequestError extends Error {
  readonly status: number | undefined;
  readonly code: string | undefined;

  constructor(message: string, status?: number, code?: string) {
    super(message);
    this.name = 'ApiRequestError';
    this.status = status;
    this.code = code;
  }
}

export function getApiErrorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message.trim()) return error.message;
  return fallback;
}
