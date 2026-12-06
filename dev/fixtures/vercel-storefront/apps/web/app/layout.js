export const metadata = { title: 'storefront (launchroom dev fixture)' };

export default function RootLayout({ children }) {
  return (
    <html lang="en">
      <body>{children}</body>
    </html>
  );
}
