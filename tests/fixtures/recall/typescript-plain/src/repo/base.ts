export class BaseRepo {
  save(item: string): void {
    this.log(item);
  }

  log(item: string): void {}
}
