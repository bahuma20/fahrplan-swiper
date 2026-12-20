import { Component, computed, input, output } from '@angular/core';
import { type Decision, type Talk } from '../api';
import { TalkCard } from './talk-card';

@Component({
  selector: 'section[appTalkDeck]',
  imports: [TalkCard],
  templateUrl: './talk-deck.html',
})
export class TalkDeck {
  readonly talk = input.required<Talk>();
  readonly categoryTitle = input.required<string>();
  readonly seen = input.required<number>();
  readonly total = input.required<number>();
  readonly error = input.required<string>();
  readonly busy = input.required<boolean>();
  readonly pending = input.required<Decision | null>();
  readonly swipe = output<Decision>();
  readonly skip = output<void>();
  readonly reload = output<void>();
  readonly disabled = computed(() => this.busy() || this.pending() !== null);
}
