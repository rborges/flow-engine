import { UserService } from './user.service';

class Formatter {
  format(text: string): string {
    return text.trim();
  }
}

export default class ReportService {
  private formatter: Formatter = new Formatter();

  constructor(private readonly users: UserService) {}

  build(id: string): string {
    return this.formatter.format(this.users.getUser(id));
  }

  summarize(id: string): string {
    return this.build(id);
  }

  loose(client, id: string): string {
    return client.getUser(id);
  }
}
