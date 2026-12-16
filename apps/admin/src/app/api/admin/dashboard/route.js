import { backendRequest } from '../_backend';
import { getShowcaseAdminResponse, isAdminShowcaseMode } from 'src/lib/showcase-admin-data';

export async function GET() {
  if (isAdminShowcaseMode()) {
    return Response.json(getShowcaseAdminResponse('/api/admin/dashboard', 'GET'));
  }
  try { return await backendRequest('/api/admin/dashboard'); }
  catch { return Response.json({ message: 'Unable to connect to the admin service.' }, { status: 502 }); }
}
