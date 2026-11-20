/** Client mirror of backend ReportCatalog - sections drive what the run view shows. */

export type ReportSection =
  | 'kpis'
  | 'sl_formula'
  | 'volume'
  | 'result_mix'
  | 'wait_buckets'
  | 'wait_percentiles'
  | 'talk_buckets'
  | 'by_queue'
  | 'by_agent'
  | 'agent_kpis'
  | 'pause'
  | 'pause_by_agent'
  | 'calls'
  | 'missed_rings'
  | 'by_hour'
  | 'by_dow'
  | 'heatmap'
  | 'peaks'
  | 'period_delta'
  | 'breaches'
  | 'outliers'
  | 'agent_by_queue'
  | 'productivity';

export type CatalogReport = {
  id: string;
  label_key: string;
  lede_key: string;
  sections: ReportSection[];
  call_filter?: string;
};

export type CatalogCategory = {
  id: string;
  label_key: string;
  lede_key: string;
  report_count: number;
  reports: CatalogReport[];
};

export function hasSection(sections: string[] | undefined, id: ReportSection): boolean {
  return Array.isArray(sections) && sections.includes(id);
}
