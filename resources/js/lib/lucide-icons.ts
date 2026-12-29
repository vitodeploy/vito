import { type IconNode } from 'lucide-react';

const directory = '/node_modules/lucide-react/dist/esm/icons';

const modules = import.meta.glob<{ __iconNode?: IconNode }>(
  ['/node_modules/lucide-react/dist/esm/icons/*.js', '!/node_modules/lucide-react/dist/esm/icons/index.js'],
  { eager: true },
);

export function findIconNode(name: string): IconNode | undefined {
  return modules[`${directory}/${name}.js`]?.__iconNode;
}
