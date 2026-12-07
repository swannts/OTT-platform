import { CONFIG } from 'src/config-global';
import { CustomerManagementPage } from 'src/features/customers/CustomerManagementPage';

export const metadata = { title: `Customers | Dashboard - ${CONFIG.site.name}` };

export default function Page() {
  return <CustomerManagementPage />;
}
