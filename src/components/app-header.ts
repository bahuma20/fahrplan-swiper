import { Component, input, output } from '@angular/core';

@Component({
  selector: 'header[appHeader]',
  template: `
    <div class="topbar-inner">
      @if (showBack()) {
        <button class="logout" type="button" [disabled]="disabled()" (click)="back.emit()"><span aria-hidden="true">←</span> Kategorien</button>
      } @else {
        <span class="brand"><span class="brand-icon" aria-hidden="true"></span> Fahrplan <strong>Swiper</strong></span>
      }
      @if (showLogout()) {
        <button class="logout" type="button" [disabled]="disabled()" (click)="logout.emit()">Abmelden <span aria-hidden="true">↗</span></button>
      } @else {
        <span class="edition">40C3 <span aria-hidden="true">/</span> 2026</span>
      }
    </div>
  `,
})
export class AppHeader {
  readonly showLogout = input.required<boolean>();
  readonly showBack = input.required<boolean>();
  readonly disabled = input.required<boolean>();
  readonly logout = output<void>();
  readonly back = output<void>();
}
