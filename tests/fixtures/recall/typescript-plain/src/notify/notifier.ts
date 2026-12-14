export interface Notifier {
  notify(message: string): void;
}

export interface UrgentNotifier extends Notifier {
  escalate(): void;
}

export function broadcast(notifier: Notifier): void {
  notifier.notify('all');
}
