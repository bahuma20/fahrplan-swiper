import { Component, computed, signal } from '@angular/core';
import { CATEGORY_LABELS, type Decision, type Talk, type TalkCategory, type TalkKind, type TalkTag, RequestError, request } from './api';
import { AppFooter } from './components/app-footer';
import { AppHeader } from './components/app-header';
import { CategorySelection } from './components/category-selection';
import { DeckStatus } from './components/deck-status';
import { LandingPage } from './components/landing-page';
import { TalkDeck } from './components/talk-deck';

type Screen = 'checking' | 'login' | 'loading' | 'categories' | 'deck' | 'load-error';

@Component({
  selector: 'app-root',
  imports: [AppFooter, AppHeader, CategorySelection, DeckStatus, LandingPage, TalkDeck],
  templateUrl: './app.html',
})
export class App {
  readonly screen = signal<Screen>('checking');
  readonly busy = signal(false);
  readonly error = signal('');
  readonly categories = signal<TalkCategory[]>([]);
  readonly tags = signal<TalkTag[]>([]);
  readonly selection = signal<{ kind: TalkKind } | { tag: string } | null>(null);
  readonly categoryTitle = computed(() => {
    const selection = this.selection();
    return selection ? ('kind' in selection ? CATEGORY_LABELS[selection.kind] : selection.tag) : '';
  });
  private readonly talks = signal<Talk[]>([]);
  readonly total = signal(0);
  readonly skipped = signal(0);
  readonly current = computed(() => this.talks()[0]);
  readonly seen = computed(() => this.total() - this.talks().length - this.skipped());
  readonly pending = signal<Decision | null>(null);

  constructor() {
    void this.restore();
  }

  private async restore() {
    try {
      const { authenticated } = await request<{ authenticated: boolean }>('session');
      if (authenticated) {
        await this.loadCategories();
      } else {
        this.screen.set('login');
      }
    } catch (error) {
      this.screen.set('login');
      this.showError(error);
    }
  }

  async login(token: string) {
    if (this.busy()) return;
    this.error.set('');
    this.busy.set(true);
    try {
      await request('session', 'POST', { token });
      await this.loadCategories();
    } catch (error) {
      this.showError(error);
    } finally {
      this.busy.set(false);
    }
  }

  async loadCategories() {
    this.error.set('');
    this.selection.set(null);
    this.talks.set([]);
    this.total.set(0);
    this.skipped.set(0);
    this.screen.set('loading');
    window.scrollTo(0, 0);
    try {
      const { categories, tags } = await request<{ categories: TalkCategory[]; tags: TalkTag[] }>('categories');
      this.categories.set(categories);
      this.tags.set(tags);
      this.screen.set('categories');
    } catch (error) {
      this.screen.set('load-error');
      this.showError(error);
    }
  }

  selectCategory(kind: TalkKind) {
    this.selection.set({ kind });
    window.scrollTo(0, 0);
    void this.loadTalks();
  }

  selectTag(tag: string) {
    this.selection.set({ tag });
    window.scrollTo(0, 0);
    void this.loadTalks();
  }

  async loadTalks() {
    const selection = this.selection();
    if (!selection) {
      await this.loadCategories();
      return;
    }
    this.error.set('');
    this.screen.set('loading');
    try {
      const query = new URLSearchParams(selection);
      const { talks, total } = await request<{ talks: Talk[]; total: number }>('talks?' + query);
      this.talks.set(talks);
      this.total.set(total);
      this.skipped.set(0);
      this.screen.set('deck');
    } catch (error) {
      this.screen.set('load-error');
      this.showError(error);
    }
  }

  async logout() {
    if (this.busy() || this.pending()) return;
    this.error.set('');
    this.busy.set(true);
    try {
      await request('session', 'DELETE');
      this.reset();
    } catch (error) {
      this.showError(error);
    } finally {
      this.busy.set(false);
    }
  }

  async swipe(decision: Decision) {
    const talk = this.current();
    if (!talk || this.pending() || this.busy()) return;
    this.pending.set(decision);
    this.error.set('');
    try {
      await request('swipes', 'POST', { eventId: talk.id, decision });
      this.talks.update(talks => talks.slice(1));
      window.scrollTo(0, 0);
    } catch (error) {
      this.showError(error);
    } finally {
      this.pending.set(null);
    }
  }

  skipTalk() {
    if (!this.current() || this.pending() || this.busy()) return;
    this.error.set('');
    this.skipped.update(count => count + 1);
    this.talks.update(talks => talks.slice(1));
    window.scrollTo(0, 0);
  }

  private reset() {
    this.categories.set([]);
    this.tags.set([]);
    this.selection.set(null);
    this.talks.set([]);
    this.total.set(0);
    this.skipped.set(0);
    this.screen.set('login');
  }

  private showError(error: unknown) {
    if (error instanceof RequestError && error.status === 401) this.reset();
    this.error.set(error instanceof RequestError ? error.message : 'Die Verbindung ist fehlgeschlagen. Versuche es erneut.');
  }
}
