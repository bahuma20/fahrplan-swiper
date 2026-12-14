import { Component, input, output } from '@angular/core';

@Component({
  selector: 'app-landing-page',
  templateUrl: './landing-page.html',
  host: { style: 'display: block' },
})
export class LandingPage {
  readonly busy = input.required<boolean>();
  readonly error = input.required<string>();
  readonly login = output<string>();
  readonly tokenUrl = 'https://events.ccc.de/congress/2026/hub/accounts/api_tokens/';

  submit(event: SubmitEvent, token: string) {
    event.preventDefault();
    if (!this.busy()) this.login.emit(token.trim());
  }
}
