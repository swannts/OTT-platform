import { redirect } from 'next/navigation';

// ----------------------------------------------------------------------

export const metadata = {
  title: 'tihd.tv Admin',
  description: 'Administration for the tihd.tv OTT platform.',
};

export default function Page() {
  redirect('/login');
}
