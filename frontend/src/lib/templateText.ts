/* WhatsApp template text helpers (Templates page + Inbox) */

/** Meta के rejection codes का आसान मतलब */
export const REJECTION_HINTS: Record<string, string> = {
  INVALID_FORMAT:
    "The template format is invalid (check variables, spacing and examples).",
  ABUSIVE_CONTENT: "Meta considered the content abusive or against policy.",
  INCORRECT_CATEGORY: "The chosen category does not match the content.",
  PROMOTIONAL:
    "The content looks promotional — submit it as a Marketing template.",
  TAG_CONTENT_MISMATCH: "The content does not match the category.",
  SCAM: "Meta flagged the content as a possible scam.",
};

export function fill(text: string, values: string[]): string {
  return text.replace(/\{\{\s*(\d+)\s*\}\}/g, (all, n: string) => {
    const v = values[Number(n) - 1];
    return v && v.trim() !== "" ? v : all;
  });
}
