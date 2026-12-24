import axios from 'axios';
import { getServerApiUrl } from '@/config/env';

function getApiBaseUrl(): string {
  if (typeof window !== 'undefined') return '/api/backend';

  // Defer failure until a request so static builds can import the client.
  return getServerApiUrl();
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
