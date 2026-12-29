import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import type {
  AppTablePagination,
  AppTableSelection,
  AppTableSort,
  AppTableSortOption,
} from './AppTableToolbar.vue';
export interface AppDataTableColumn<RowType = Record<string, unknown>> {
  key: string;
  label: string;
  /** Expanded heading for narrow details and assistive technology. */
  description?: string;
  value?: (row: RowType) => unknown;
  format?: 'text' | 'date' | 'datetime' | 'number' | 'money' | 'file-size';
  currency?: string | ((row: RowType) => string);
  align?: 'start' | 'center' | 'end';
  width?: string;
  sortable?: boolean;
  /** A short, non-interactive summary stays next to the name on collapsed rows. */
  mobile?: 'primary' | 'summary' | 'secondary' | 'hidden';
  showMobileLabel?: boolean;
  mono?: boolean;
  cellClass?: string | ((row: RowType) => string | undefined);
  emptyText?: string;
}

export type AppDataTableSort = AppTableSort;

export interface DataTableProps<Row extends object> {
  columns?: readonly AppDataTableColumn<Row>[];
  rows?: readonly Row[];
  rowKey?: keyof Row | ((row: Row) => string | number);
  /** Groups the rows on the current page in first-seen order. */
  rowGroup?: (row: Row) => { key: string; label: string };
  label: string;
  loading?: boolean;
  /** Reuse the retry handler for an explicit refresh in both populated and empty states. */
  refreshable?: boolean | { loading?: boolean; disabled?: boolean };
  error?: string | null;
  empty?: string | null;
  emptyDescription?: string;
  keepToolbarOnEmpty?: boolean;
  searchActive?: boolean;
  searchEmpty?: string | null;
  localSearch?: boolean;
  localSort?: boolean;
  localPagination?: boolean;
  localPage?: { size: number; offset: number };
  pagination?: AppTablePagination;
  sortDescription?: string;
  sortOptions?: readonly AppTableSortOption[];
  searchLabel?: string;
  rowMenu?: (row: Row) => readonly ContextMenuItem[];
  selectable?: boolean;
  animatedSelection?: boolean;
  toolbarSelection?: AppTableSelection;
  toolbarLabel?: string;
  advancedActive?: boolean;
  toolbarClass?: string;
  externalToolbar?: boolean;
  selected?: readonly (string | number)[];
  rowSelectable?: (row: Row) => boolean;
  rowAttrs?: (row: Row) => Record<string, unknown>;
  rowSelectionLabel?: (row: Row) => string;
  sort?: AppDataTableSort | null;
  rowClass?: string | ((row: Row) => string | undefined);
  routePanel?: boolean;
  animatePageChanges?: boolean;
  stickyFirstColumn?: boolean;
  focusable?: boolean | undefined;
  fixed?: boolean;
  innerRules?: boolean;
  maxHeight?: string;
  tableClass?: string;
  minWidth?: string;
  mobileLayout?: 'table' | 'list' | 'accordion';
  /** The enclosing section supplies the surface for the accordion. */
  embedded?: boolean;
  actionsLabel?: string;
}

export interface DataTableEvents<Row extends object> {
  retry: [];
  'clear-search': [];
  'update:selected': [value: Array<string | number>];
  'exit-selection': [];
  'update:selection': [active: boolean];
  'bulk-action': [action: string];
  'update:sort': [value: AppDataTableSort | null];
  'update:offset': [offset: number];
  'update:pageSize': [size: number];
  'row-command': [item: MenuItem, row: Row];
}

// withDefaults resolves these before the row model and interaction handlers run.
export type ResolvedTableProps<Row extends object> = DataTableProps<Row> &
  Required<
    Pick<
      DataTableProps<Row>,
      'columns' | 'rows' | 'selected' | 'selectable' | 'loading' | 'searchActive'
    >
  >;
