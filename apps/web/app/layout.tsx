import type { Metadata, Viewport } from 'next';
import { Inter } from 'next/font/google';
import { DocumentLanguage } from '@eora/ui';
import { ServiceWorker } from '@/components/service-worker';
import './globals.css';

const inter = Inter({ subsets: ['latin'], variable: '--font-inter', display: 'swap' });

export const metadata: Metadata = {
  title: { default: 'EORA Suite', template: '%s · EORA Suite' },
  description: 'Manufacturing operations, from customer order to delivered goods.',
  // iPhone and iPad: "Add to Home Screen" opens EORA without the address bar (they read this, not the manifest alone)
  appleWebApp: { capable: true, title: 'EORA' },
};

export const viewport: Viewport = { themeColor: '#172554', width: 'device-width', initialScale: 1 };

export default function RootLayout({ children }: { children: React.ReactNode }) {
  return (
    <html lang="en" className={inter.variable}>
      <body>
        {children}
        <DocumentLanguage />
        <ServiceWorker />
      </body>
    </html>
  );
}
