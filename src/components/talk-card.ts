import { Component, computed, input, output, signal } from '@angular/core';
import { Marked } from 'marked';
import { type Decision, type Talk } from '../api';

@Component({
  selector: 'article[appTalkCard]',
  templateUrl: './talk-card.html',
  host: {
    '[class.dragging]': 'dragging()',
    '[class.pending]': 'pending()',
    '[style.transform]': 'transform()',
    '(pointerdown)': 'startGesture($event)',
    '(pointermove)': 'moveGesture($event)',
    '(pointerup)': 'endGesture($event)',
    '(pointercancel)': 'cancelPointer($event)',
    '(lostpointercapture)': 'onLostPointerCapture($event)',
  },
})
export class TalkCard {
  readonly talk = input.required<Talk>();
  readonly disabled = input.required<boolean>();
  readonly pending = input.required<boolean>();
  readonly swipe = output<Decision>();
  readonly brokenBanner = signal('');
  readonly offset = signal(0);
  readonly dragging = signal(false);
  private readonly markdown = new Marked({ renderer: { image: () => '', html: () => '' } });
  readonly description = computed(() => this.markdown.parse(this.talk().description ?? '', { async: false }));
  readonly transform = computed(() => `translateX(${this.offset()}px) rotate(${this.offset() / 20}deg)`);
  private gesture?: { pointer: number; x: number; y: number };

  startGesture(event: PointerEvent) {
    if (event.pointerType === 'mouse' || !event.isPrimary || this.disabled()
        || (event.target as HTMLElement).closest('a[href]:not(.talk-title-link), button, [tabindex]:not(.talk-scroll)')) return;
    this.gesture = { pointer: event.pointerId, x: event.clientX, y: event.clientY };
  }

  moveGesture(event: PointerEvent) {
    const start = this.gesture;
    if (!start || start.pointer !== event.pointerId) return;
    const x = event.clientX - start.x;
    const y = event.clientY - start.y;
    if (!this.dragging()) {
      if (Math.abs(y) > 10 && Math.abs(y) > Math.abs(x)) {
        this.resetGesture();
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
    this.resetGesture();
    if (Math.abs(offset) >= 70 && !this.disabled()) {
      this.swipe.emit(offset < 0 ? 'like' : 'pass');
    }
  }

  cancelPointer(event: PointerEvent) {
    if (this.gesture?.pointer === event.pointerId) this.resetGesture();
  }

  onLostPointerCapture(event: PointerEvent) {
    // Taking capture from a child emits a bubbling lostpointercapture on that child.
    if (event.target === event.currentTarget) this.cancelPointer(event);
  }

  private resetGesture() {
    this.gesture = undefined;
    this.dragging.set(false);
    this.offset.set(0);
  }
}
