import { CONFIG } from 'src/config-global';

import { CustomerManagementPage } from 'src/features/customers/CustomerManagementPage';

// ----------------------------------------------------------------------

export const metadata = { title: `User list | Dashboard - ${CONFIG.site.name}` };

export default function Page() {
  return <CustomerManagementPage />;
}
