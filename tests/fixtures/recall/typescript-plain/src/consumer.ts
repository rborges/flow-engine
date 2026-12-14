import { Gadget, tool } from './barrel';

export function use(): void {
  tool();
  const gadget = new Gadget('x');
}
