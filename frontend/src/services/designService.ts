import { api } from "@/lib/api";
import { config } from "@/lib/config";
import type {
  DesignDetail,
  DesignDocument,
  DesignSummary,
  EditorFont,
} from "@/types/designs";

/** Image editor के designs — current workspace */
export const designService = {
  async list(
    search = "",
  ): Promise<{ data: DesignSummary[]; can: { create: boolean } }> {
    const { data } = await api.get("/designs", {
      params: search ? { search } : {},
    });
    return data;
  },

  async fonts(): Promise<EditorFont[]> {
    const { data } = await api.get<{ data: EditorFont[] }>("/designs/fonts");
    return data.data;
  },

  async get(id: string): Promise<DesignDetail> {
    const { data } = await api.get<{ data: DesignDetail }>(`/designs/${id}`);
    return data.data;
  },

  async create(
    name: string,
    document: DesignDocument,
    template?: string,
  ): Promise<DesignDetail> {
    const { data } = await api.post<{ data: DesignDetail }>("/designs", {
      name,
      document,
      template,
    });
    return data.data;
  },

  /** Save — document JSON + छोटा JPEG thumbnail; version पुराना हो तो 409 */
  async save(
    id: string,
    name: string,
    document: DesignDocument,
    version: number,
    thumbnail: Blob | null,
  ): Promise<DesignDetail> {
    const form = new FormData();
    form.append("name", name);
    form.append("version", String(version));
    form.append("document", JSON.stringify(document));
    if (thumbnail) form.append("thumbnail", thumbnail, "thumbnail.jpg");
    const { data } = await api.post<{ data: DesignDetail }>(
      `/designs/${id}`,
      form,
    );
    return data.data;
  },

  async duplicate(id: string): Promise<DesignSummary> {
    const { data } = await api.post<{ data: DesignSummary }>(
      `/designs/${id}/duplicate`,
    );
    return data.data;
  },

  async remove(id: string): Promise<void> {
    await api.delete(`/designs/${id}`);
  },

  async exportToAssets(
    id: string,
    file: Blob,
    ext: "png" | "jpg",
  ): Promise<string> {
    const form = new FormData();
    form.append("file", file, `design.${ext}`);
    const { data } = await api.post<{ message: string }>(
      `/designs/${id}/assets`,
      form,
    );
    return data.message;
  },

  thumbnailUrl(d: Pick<DesignSummary, "id" | "version">): string {
    return `${config.apiUrl}/designs/${d.id}/thumbnail?v=${d.version}`;
  },
};
