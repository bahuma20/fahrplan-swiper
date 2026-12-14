import { Component, computed, signal } from '@angular/core';
import { type Decision, type Talk, RequestError, request } from './api';
import { AppFooter } from './components/app-footer';
import { AppHeader } from './components/app-header';
import { DeckStatus } from './components/deck-status';
import { LandingPage } from './components/landing-page';
import { TalkDeck } from './components/talk-deck';

type Screen = 'checking' | 'login' | 'loading' | 'deck' | 'load-error';

@Component({
  selector: 'app-root',
  imports: [AppFooter, AppHeader, DeckStatus, LandingPage, TalkDeck],
  templateUrl: './app.html',
})
export class App {
  readonly screen = signal<Screen>('checking');
  readonly busy = signal(false);
  readonly error = signal('');
  private readonly talks = signal<Talk[]>([]);
  readonly total = signal(0);
  readonly current = computed(() => this.talks()[0]);
  readonly seen = computed(() => this.total() - this.talks().length);
  readonly pending = signal<Decision | null>(null);

  constructor() {
    void this.restore();
  }

  private async restore() {
    try {
      const { authenticated } = await request<{ authenticated: boolean }>('session');
      if (authenticated) {
        await this.loadTalks();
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
      await this.loadTalks();
    } catch (error) {
      this.showError(error);
    } finally {
      this.busy.set(false);
    }
  }

  async loadTalks() {
    this.error.set('');
    this.screen.set('loading');
    try {
      const { talks, total } = await request<{ talks: Talk[]; total: number }>('talks');
      this.talks.set(talks);
      this.total.set(total);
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

  private reset() {
    this.talks.set([]);
    this.total.set(0);
    this.screen.set('login');
  }

  private showError(error: unknown) {
    if (error instanceof RequestError && error.status === 401) this.reset();
    this.error.set(error instanceof RequestError ? error.message : 'Die Verbindung ist fehlgeschlagen. Versuche es erneut.');
  }
}
