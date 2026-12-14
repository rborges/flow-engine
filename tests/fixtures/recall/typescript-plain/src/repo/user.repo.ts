import { BaseRepo } from './base';

export class UserRepo extends BaseRepo {
  store(name: string): void {
    this.save(name);
  }

  log(item: string): void {
    super.log(item);
  }
}

class AuditRepo extends UserRepo {
  audit(): void {
    this.save('audit');
    this.store('audit');
  }
}
