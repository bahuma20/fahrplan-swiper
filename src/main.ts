import { Component, computed, signal } from '@angular/core';
import { bootstrapApplication } from '@angular/platform-browser';
import { Marked } from 'marked';

interface Talk {
  id: string;
  title: string;
  track: string | null;
  abstract: string | null;
  description: string | null;
  tags: string[];
  speakers: { username: string | null; displayName: string }[];
  imageUrl: string | null;
}

type Decision = 'like' | 'pass';
type Screen = 'checking' | 'login' | 'loading' | 'deck' | 'load-error';

class RequestError extends Error {
  constructor(readonly status: number, message: string) {
    super(message);
  }
}

async function request<T>(path: string, method = 'GET', body?: object): Promise<T> {
  const response = await fetch('/api/' + path, {
    method,
    headers: { 'X-Fahrplan': '1', ...(body && { 'Content-Type': 'application/json' }) },
    body: body && JSON.stringify(body),
    signal: AbortSignal.timeout(45_000),
  });
  const data = await response.json().catch(() => null);
  if (!response.ok || !data) {
    throw new RequestError(response.status, data?.message || 'Der Server antwortet gerade nicht korrekt.');
  }
  return data;
}

@Component({
  selector: 'app-root',
  templateUrl: './app.html',
})
class App {
  readonly tokenUrl = 'https://events.ccc.de/congress/2026/hub/accounts/api_tokens/';
  readonly scheduleUrl = 'https://events.ccc.de/congress/2026/hub/de/schedule/?mode=list&favorited=1&kind=all';
  readonly screen = signal<Screen>('checking');
  readonly busy = signal(false);
  readonly error = signal('');
  readonly talks = signal<Talk[]>([]);
  readonly total = signal(0);
  readonly current = computed(() => this.talks()[0]);
  readonly seen = computed(() => this.total() - this.talks().length);
  readonly brokenBanner = signal('');
  readonly offset = signal(0);
  readonly dragging = signal(false);
  readonly pending = signal<Decision | null>(null);
  private readonly markdown = new Marked({ renderer: { image: () => '', html: () => '' } });
  readonly description = computed(() => this.markdown.parse(this.current()?.description ?? '', { async: false }));
  private gesture?: { pointer: number; x: number; y: number };

  constructor() {
    void this.restore();
  }

  async restore() {
    this.error.set('');
    this.screen.set('checking');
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

  async login(event: SubmitEvent, input: HTMLInputElement) {
    event.preventDefault();
    if (this.busy()) return;
    this.error.set('');
    this.busy.set(true);
    try {
      await request('session', 'POST', { token: input.value.trim() });
      input.value = '';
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
    } catch (error) {
      this.showError(error);
    } finally {
      this.pending.set(null);
    }
  }

  startGesture(event: PointerEvent) {
    if (event.pointerType === 'mouse' || !event.isPrimary || this.pending() || this.busy()
        || (event.target as HTMLElement).closest('a, button, [tabindex]')) return;
    this.gesture = { pointer: event.pointerId, x: event.clientX, y: event.clientY };
  }

  moveGesture(event: PointerEvent) {
    const start = this.gesture;
    if (!start || start.pointer !== event.pointerId) return;
    const x = event.clientX - start.x;
    const y = event.clientY - start.y;
    if (!this.dragging()) {
      if (Math.abs(y) > 10 && Math.abs(y) > Math.abs(x)) {
        this.cancelGesture();
        return;
      }
      if (Math.abs(x) < 10 || Math.abs(x) < Math.abs(y)) return;
      this.dragging.set(true);
      (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
    }
    this.offset.set(Math.max(-200, Math.min(200, x)));
  }

  endGesture(event: PointerEvent) {
    if (this.gesture?.pointer !== event.pointerId) return;
    const offset = this.offset();
    this.cancelGesture();
    if (Math.abs(offset) >= 70) {
      void this.swipe(offset < 0 ? 'like' : 'pass');
    }
  }

  cancelGesture() {
    this.gesture = undefined;
    this.dragging.set(false);
    this.offset.set(0);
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

bootstrapApplication(App).catch(error => console.error(error));
