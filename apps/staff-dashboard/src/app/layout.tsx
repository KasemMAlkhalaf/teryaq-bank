import type { Metadata } from 'next';
import { Cairo } from 'next/font/google';
import type { ReactNode } from 'react';

import './globals.css';
import { Providers } from './providers';

const cairo = Cairo({ subsets: ['arabic', 'latin'], variable: '--font-cairo', display: 'swap' });

export const metadata: Metadata = {
  title: 'ترياق بنك | لوحة الموظفين',
  description: 'العملاء، التوثيق، الامتثال، التجار، الوكلاء والدفتر',
  robots: { index: false, follow: false },
};

/** The public demo build (DEMO_NOTICE=1 at build time) says it is not a real bank. */
const demo = process.env.DEMO_NOTICE === '1';

export default function RootLayout({ children }: { children: ReactNode }) {
  return (
    <html lang="ar" dir="rtl" className={cairo.variable}>
      <body className="min-h-dvh font-sans antialiased">
        {demo && (
          <div className="bg-amber-700 px-3 py-1 text-center text-xs font-bold text-white">
            نسخة تجريبية للعرض · ليست بنكاً حقيقياً · البيانات وهمية وتُمسح يومياً
          </div>
        )}
        <Providers>{children}</Providers>
      </body>
    </html>
  );
}
