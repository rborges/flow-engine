export class Widget {
  helper(): void {}

  constructor(private readonly name: string) {}

  render(): string {
    return this.name;
  }
}

export class Plain {
  first(): void {}
  second(): void {}
}
