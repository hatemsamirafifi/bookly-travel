import { render, screen } from '@testing-library/react';
import { NextIntlClientProvider } from 'next-intl';
import BlogCard from '../BlogCard';
import BlogDetail from '../BlogDetail';
import type { BlogPostCard, BlogPostDetail } from '@/lib/api/types';
import enMessages from '../../../../messages/en.json';
import esMessages from '../../../../messages/es.json';
import itMessages from '../../../../messages/it.json';

jest.mock('next-intl', () => jest.requireActual('@/test-utils/catalogIntl'));

jest.mock('next/image', () => ({
  __esModule: true,
  default: ({ src, alt }: { src: string; alt: string }) => (
    // eslint-disable-next-line @next/next/no-img-element
    <img src={src} alt={alt} />
  ),
}));

const LOCALES = [
  { locale: 'en', messages: enMessages },
  { locale: 'es', messages: esMessages },
  { locale: 'it', messages: itMessages },
] as const;

const baseCard: BlogPostCard = {
  id: 42,
  slug: 'hidden-gems-florence',
  title: 'Hidden Gems in Florence',
  excerpt: 'Explore quiet neighborhoods and artisan workshops.',
  cover_image_url: 'https://cdn.test/florence.jpg',
  cover_image_blur: null,
  reading_time: 5,
  published_at: '2026-05-15T10:00:00Z',
  is_featured: false,
  translation_warning: null,
  category: {
    slug: 'city-guides',
    name: 'City Guides',
  },
  author: {
    display_name: 'Elena Conti',
    avatar_url: 'https://cdn.test/elena.jpg',
  },
};

const baseDetail: BlogPostDetail = {
  ...baseCard,
  body: '<p>Full travel guide content.</p>',
  updated_at: null,
  seo: {
    meta_title: 'Hidden Gems in Florence',
    meta_description: 'Explore quiet neighborhoods and artisan workshops.',
    canonical_url: 'https://bookly.test/blog/hidden-gems-florence',
    hreflang: {},
  },
  related_tours: [],
  related_posts: [],
};

describe('blog.partialTranslation locale parity', () => {
  it.each(LOCALES)(
    'renders BlogCard partial translation marker in $locale from real catalog',
    ({ locale, messages }) => {
      render(
        <NextIntlClientProvider locale={locale} messages={messages}>
          <BlogCard
            post={{ ...baseCard, translation_warning: 'partial_translation' }}
            locale={locale}
          />
        </NextIntlClientProvider>
      );

      expect(screen.getByTitle(messages.blog.partialTranslation)).toHaveTextContent('EN');
    }
  );

  it.each(LOCALES)(
    'renders BlogDetail partial translation notice in $locale from real catalog',
    ({ locale, messages }) => {
      render(
        <NextIntlClientProvider locale={locale} messages={messages}>
          <BlogDetail
            post={{ ...baseDetail, translation_warning: 'partial_translation' }}
            locale={locale}
          />
        </NextIntlClientProvider>
      );

      expect(screen.getByText(messages.blog.partialTranslation)).toBeInTheDocument();
    }
  );

  it.each(LOCALES)(
    'omits partial translation marker in $locale when translation_warning is null',
    ({ locale, messages }) => {
      const { unmount } = render(
        <NextIntlClientProvider locale={locale} messages={messages}>
          <BlogCard post={baseCard} locale={locale} />
        </NextIntlClientProvider>
      );

      expect(screen.queryByTitle(messages.blog.partialTranslation)).not.toBeInTheDocument();
      unmount();

      render(
        <NextIntlClientProvider locale={locale} messages={messages}>
          <BlogDetail post={baseDetail} locale={locale} />
        </NextIntlClientProvider>
      );

      expect(screen.queryByText(messages.blog.partialTranslation)).not.toBeInTheDocument();
    }
  );
});
