export type AssetStatus = "pending" | "approved" | "disabled";

export type AssetSource = {
  key: string;
  name: string;
  kind: "stock_api" | "bundled" | "platform";
  asset_types: string[];
  website_url: string;
  license_name: string;
  license_url: string;
  license_summary: string;
  commercial_use: boolean;
  attribution_required: boolean;
  restrictions: string[];
  api_rules: string[];
  storage_mode: "hotlink" | "download" | "bundled";
  license_verified_at: string | null;
  api_terms_verified_at: string | null;
  verified: boolean;
  available: boolean;
};

export type AdminAssetSource = AssetSource & {
  is_enabled: boolean;
  configured: boolean;
  blockers: string[];
  verification_notes: string | null;
  verified_by: string | null;
  env_key: string | null;
  assets: Partial<Record<AssetStatus, number>>;
};

export type TextLayer = {
  type: "text";
  key: string;
  label: string;
  text: string;
  x: number;
  y: number;
  w: number;
  size: number;
  weight: number;
  color: string;
  align: "left" | "center" | "right";
  font: string;
  lines: number;
};

export type TemplateLayer =
  | TextLayer
  | {
      type: "rect";
      x: number;
      y: number;
      w: number;
      h: number;
      color: string;
      radius?: number;
      opacity?: number;
    }
  | {
      type: "circle";
      cx: number;
      cy: number;
      r: number;
      color: string;
      opacity?: number;
    };

export type TemplateContent = {
  width: number;
  height: number;
  background:
    | { type: "color"; color: string }
    | { type: "gradient"; from: string; to: string };
  photo?: { x: number; y: number; w: number; h: number; radius: number };
  layers: TemplateLayer[];
};

export type LibraryAsset = {
  id: string;
  type: string;
  title: string;
  description: string | null;
  tags: string[];
  source: string | null;
  source_name: string | null;
  source_url: string;
  author_name: string | null;
  author_url: string | null;
  license_name: string;
  license_url: string;
  attribution_text: string | null;
  commercial_use: boolean;
  width: number | null;
  height: number | null;
  has_file: boolean;
  content:
    | (TemplateContent & {
        family?: string;
        category?: string;
        weights?: number[];
      })
    | null;
  status: AssetStatus;
  status_reason: string | null;
  reviewed_at: string | null;
  reviewed_by?: string | null;
  created_at: string | null;
};

export type LibraryResponse = {
  sources: AssetSource[];
  templates: LibraryAsset[];
  fonts: LibraryAsset[];
  images: LibraryAsset[];
  can: { upload: boolean; manage: boolean };
};

export type StockItem = {
  id: string;
  type: "image" | "illustration";
  title: string;
  width: number;
  height: number;
  thumb_url: string | null;
  preview_url: string | null;
  file_url: string | null;
  source_url: string;
  author_name: string;
  author_url: string | null;
  attribution_text: string;
};

export type StockSearchResult = {
  source: AssetSource;
  items: StockItem[];
  total: number;
  page: number;
  has_more: boolean;
};

export type TenantAsset = {
  id: string;
  origin: "upload" | "stock" | "design";
  type: "image" | "illustration" | "design";
  title: string;
  tags: string[];
  source: string | null;
  source_name: string | null;
  source_url: string | null;
  source_asset_id: string | null;
  author_name: string | null;
  author_url: string | null;
  license_type: string;
  license_name: string;
  license_url: string | null;
  attribution_text: string | null;
  rights_confirmed_at: string | null;
  has_file: boolean;
  external_url: string | null;
  thumbnail_url: string | null;
  mime_type: string | null;
  file_size: number | null;
  width: number | null;
  height: number | null;
  content: Record<string, unknown> | null;
  status: AssetStatus;
  status_reason: string | null;
  reviewed_at: string | null;
  created_by: string | null;
  created_at: string | null;
  can: { edit: boolean; approve: boolean; disable: boolean; delete: boolean };
};

export type TenantAssetsResponse = {
  data: TenantAsset[];
  counts: Record<AssetStatus, number>;
  license_types: Record<string, string>;
};
