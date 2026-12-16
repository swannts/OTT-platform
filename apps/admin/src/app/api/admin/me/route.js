import { backendRequest, TOKEN_COOKIE } from '../_backend';
import { cookies } from 'next/headers';
import { isAdminShowcaseMode, SHOWCASE_ADMIN_USER } from 'src/lib/showcase-admin-data';

export async function GET() {
  if (isAdminShowcaseMode()) {
    return Response.json({ user: SHOWCASE_ADMIN_USER });
  }
  try {
    const response = await backendRequest('/api/admin/me');
    if (response.status === 401 || response.status === 403) {
      const cookieStore = await cookies();
      cookieStore.delete(TOKEN_COOKIE);
    }
    return response;
  }
  catch { return Response.json({ message: 'Unable to connect to the admin service.' }, { status: 502 }); }
}
