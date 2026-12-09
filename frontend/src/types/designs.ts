export type DesignBackground = {
  type: "color" | "gradient";
  color: string;
  from: string | null;
  to: string | null;
  image: string | null;
};

type Base = { id: string; x: number; y: number; w: number; opacity: number };

export type TextElement = Base & {
  type: "text";
  text: string;
  font: string;
  size: number;
  weight: 400 | 600 | 700;
  color: string;
  align: "left" | "center" | "right";
  italic: boolean;
  line_height: number;
};

export type ImageElement = Base & {
  type: "image";
  h: number;
  asset: string | null;
  fit: "cover" | "contain";
  role: "photo" | "logo";
  radius: number;
};

export type ShapeElement = Base & {
  type: "rect" | "ellipse";
  h: number;
  color: string;
  radius: number;
};

export type DesignElement = TextElement | ImageElement | ShapeElement;

export type DesignDocument = {
  width: number;
  height: number;
  background: DesignBackground;
  elements: DesignElement[];
};

export type DesignSummary = {
  id: string;
  name: string;
  width: number;
  height: number;
  template: { id: string; title: string } | null;
  has_thumbnail: boolean;
  version: number;
  created_by: string | null;
  updated_by: string | null;
  created_at: string | null;
  updated_at: string | null;
  can: { edit: boolean; delete: boolean };
};

export type DesignDetail = DesignSummary & {
  document: DesignDocument;
  assets: {
    id: string;
    title: string;
    license_name: string;
    attribution_text: string | null;
    usable: boolean;
  }[];
};

export type EditorFont = {
  family: string;
  category: string | null;
  weights: number[];
  license_name: string;
  license_url: string;
};
