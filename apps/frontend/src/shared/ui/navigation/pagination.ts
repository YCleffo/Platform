export interface PaginationOptions {
  mode?: 'offset' | 'pages' | 'cursor';
  offset?: number;
  limit?: number;
  total?: number | null;
  hasMore?: boolean;
  /** An explicit null marks the final offset page. When omitted, total or hasMore applies. */
  nextOffset?: number | null;
  page?: number;
  pageCount?: number;
  hasPrev?: boolean;
  hasNext?: boolean;
  pageSize?: number;
  pageSizeOptions?: readonly number[];
}

/** The pager and its layout slots must disappear together when nothing can be changed. */
export function paginationState({
  mode = 'offset',
  offset = 0,
  limit = 20,
  total,
  nextOffset,
  hasMore = false,
  page = 1,
  pageCount = 1,
  hasPrev = false,
  hasNext = false,
  pageSize,
  pageSizeOptions = [],
  showNavigation = true,
}: PaginationOptions & { showNavigation?: boolean }) {
  const safeLimit = Number.isSafeInteger(limit) && limit > 0 ? limit : 20;
  const safeOffset = Number.isSafeInteger(offset) && offset > 0 ? offset : 0;
  const currentPage =
    mode === 'pages' ? Math.max(1, Math.ceil(page)) : Math.floor(safeOffset / safeLimit) + 1;
  let totalPages = 0;
  if (mode === 'pages') totalPages = Math.max(1, Math.ceil(pageCount));
  if (mode === 'offset' && total != null) totalPages = Math.max(1, Math.ceil(total / safeLimit));

  const next = nextOffset === undefined ? safeOffset + safeLimit : nextOffset;
  const nextPageOffset =
    next !== null &&
    Number.isSafeInteger(next) &&
    next > safeOffset &&
    (nextOffset !== undefined || hasMore || (total != null && next < total))
      ? next
      : null;
  const canPrev = mode === 'pages' ? hasPrev && currentPage > 1 : safeOffset > 0;
  const canNext = mode === 'pages' ? hasNext && currentPage < totalPages : nextPageOffset !== null;
  const hasPages = canPrev || canNext || totalPages > 1;
  const showControls = showNavigation && (mode === 'cursor' ? hasMore : hasPages);
  // A larger page size can collapse the list to one page. Keep the option to shrink it again.
  const selectablePageSize =
    mode !== 'cursor' &&
    pageSize !== undefined &&
    pageSizeOptions.length > 1 &&
    (total == null ? hasPages : total > Math.min(...pageSizeOptions));
  return {
    safeLimit,
    safeOffset,
    currentPage,
    totalPages,
    nextPageOffset,
    canPrev,
    canNext,
    showControls,
    selectablePageSize,
    visible: showControls || selectablePageSize,
  };
}
