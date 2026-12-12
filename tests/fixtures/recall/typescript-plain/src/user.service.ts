import { formatName } from './helpers';

export class UserService {
  getUser(id: string): string {
    return this.normalize(id);
  }

  normalize(id: string): string {
    return formatName(id);
  }
}
