/** @type {import('tailwindcss').Config} */
export default {
  content: ['./src/**/*.{astro,html,js,jsx,md,mdx,ts,tsx}'],
  theme: {
    extend: {
      colors: {
        offwhite: '#FAF9F6',
        stone: '#F2F0EC',
        hairline: '#E5E2DC',
        ink: '#0F1C26',
        muted: '#4A5568',
        subtle: '#64748B',
        sssiRed: '#A80000',
        sssiRedHover: '#850000',
        sssiRedTint: '#FDF2F2',
        sssiRedBorder: '#F0D4D4',
        emeraldLive: '#0F766E',
      },
      fontFamily: {
        display: ['"Plus Jakarta Sans"', 'Inter', 'sans-serif'],
        sans: ['Inter', 'system-ui', 'sans-serif'],
        mono: ['"JetBrains Mono"', 'monospace'],
      },
    },
  },
  plugins: [],
};
