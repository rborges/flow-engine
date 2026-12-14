import { Notifier, UrgentNotifier } from './notifier';

export class EmailNotifier implements Notifier {
  notify(message: string): void {}
}

export class HtmlEmailNotifier extends EmailNotifier {
  notify(message: string): void {}
}

export class PagerNotifier implements UrgentNotifier {
  notify(message: string): void {}

  escalate(): void {}
}

export function direct(email: EmailNotifier): void {
  email.notify('one');
}
