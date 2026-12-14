import { Notifier } from './notify';

export class AlertService {
  constructor(private readonly notifier: Notifier) {}

  raise(message: string): void {
    this.notifier.notify(message);
  }
}
