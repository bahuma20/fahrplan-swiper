import { Component, input, output } from '@angular/core';

export type DeckStatusMode = 'checking' | 'loading' | 'load-error' | 'complete';

@Component({
  selector: 'section[appDeckStatus]',
  templateUrl: './deck-status.html',
  host: {
    '[class.finish]': 'mode() === "complete"',
    '[attr.role]': 'mode() === "checking" || mode() === "loading" ? "status" : null',
  },
})
export class DeckStatus {
  readonly mode = input.required<DeckStatusMode>();
  readonly categoryTitle = input.required<string>();
  readonly total = input.required<number>();
  readonly skipped = input(0);
  readonly error = input.required<string>();
  readonly busy = input.required<boolean>();
  readonly retry = output<void>();
  readonly back = output<void>();
  readonly scheduleUrl = 'https://events.ccc.de/congress/2026/hub/de/schedule/?mode=list&favorited=1&kind=all';
}
