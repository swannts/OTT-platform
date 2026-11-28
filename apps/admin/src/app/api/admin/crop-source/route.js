import { backendRequest } from '../_backend';

const STORAGE_PATH = /^\/storage\/(?:[A-Za-z0-9._-]+\/)*[A-Za-z0-9._-]+$/;

export async function GET(request) {
  const path = new URL(request.url).searchParams.get('path') || '';
  if (!STORAGE_PATH.test(path) || path.split('/').some((segment) => segment === '.' || segment === '..')) {
    return Response.json({ message: 'Invalid crop source.' }, { status: 400 });
  }

  try {
    const response = await backendRequest(path);
    if (!response.ok) return Response.json({ message: 'The stored image could not be loaded.' }, { status: response.status });

    const contentType = response.headers.get('content-type') || '';
    if (!contentType.startsWith('image/')) {
      return Response.json({ message: 'The crop source is not an image.' }, { status: 415 });
    }

    return new Response(await response.arrayBuffer(), {
      status: 200,
      headers: {
        'Content-Type': contentType,
        'Cache-Control': 'private, no-store',
        'X-Content-Type-Options': 'nosniff',
      },
    });
  } catch {
    return Response.json({ message: 'Unable to load the stored crop source.' }, { status: 502 });
  }
}
