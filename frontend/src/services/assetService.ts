import { api } from "@/lib/api";
import { config } from "@/lib/config";
import type {
  AdminAssetSource,
  AssetStatus,
  LibraryAsset,
  LibraryResponse,
  StockSearchResult,
  TenantAsset,
  TenantAssetsResponse,
} from "@/types/assets";

type Saved = { message: string; data: TenantAsset };

/** Free assets + templates library — current workspace */
export const assetService = {
  async library(): Promise<LibraryResponse> {
    const { data } = await api.get<LibraryResponse>("/assets/library");
    return data;
  },

  async stockSearch(
    source: string,
    q: string,
    type: string,
    page: number,
  ): Promise<StockSearchResult> {
    const { data } = await api.get<StockSearchResult>("/assets/stock/search", {
      params: { source, q, type, page },
    });
    return data;
  },

  async stockSave(source: string, id: string): Promise<Saved> {
    const { data } = await api.post<Saved>("/assets/stock", { source, id });
    return data;
  },

  async mine(params: {
    status?: string;
    type?: string;
    search?: string;
  }): Promise<TenantAssetsResponse> {
    const { data } = await api.get<TenantAssetsResponse>("/assets/mine", {
      params: Object.fromEntries(Object.entries(params).filter(([, v]) => v)),
    });
    return data;
  },

  async upload(form: FormData): Promise<Saved> {
    const { data } = await api.post<Saved>("/assets/mine", form);
    return data;
  },

  async saveDesign(form: FormData): Promise<Saved> {
    const { data } = await api.post<Saved>("/assets/mine/designs", form);
    return data;
  },

  async update(id: string, payload: Record<string, unknown>): Promise<Saved> {
    const { data } = await api.patch<Saved>(`/assets/mine/${id}`, payload);
    return data;
  },

  async approve(id: string): Promise<Saved> {
    const { data } = await api.post<Saved>(`/assets/mine/${id}/approve`);
    return data;
  },

  async disable(id: string, reason: string): Promise<Saved> {
    const { data } = await api.post<Saved>(`/assets/mine/${id}/disable`, {
      reason,
    });
    return data;
  },

  async remove(id: string): Promise<void> {
    await api.delete(`/assets/mine/${id}`);
  },

  /** <img src> — session cookie से (same site) */
  fileUrl(asset: Pick<TenantAsset, "id">): string {
    return `${config.apiUrl}/assets/mine/${asset.id}/file`;
  },

  libraryFileUrl(asset: Pick<LibraryAsset, "id">): string {
    return `${config.apiUrl}/assets/library/${asset.id}/file`;
  },

  /** Canvas के लिए CORS-clean blob (credentials के साथ) */
  async fileBlob(asset: Pick<TenantAsset, "id">): Promise<Blob> {
    const { data } = await api.get<Blob>(`/assets/mine/${asset.id}/file`, {
      responseType: "blob",
    });
    return data;
  },
};

/** Super admin — sources + platform library */
export const adminAssetService = {
  async sources(): Promise<AdminAssetSource[]> {
    const { data } = await api.get<{ data: AdminAssetSource[] }>(
      "/admin/asset-sources",
    );
    return data.data;
  },

  async updateSource(
    key: string,
    action: string,
    notes?: string,
  ): Promise<string> {
    const { data } = await api.patch<{ message: string }>(
      `/admin/asset-sources/${key}`,
      { action, notes },
    );
    return data.message;
  },

  async assets(params: {
    status?: string;
    type?: string;
    search?: string;
  }): Promise<{
    data: LibraryAsset[];
    counts: Partial<Record<AssetStatus, number>>;
  }> {
    const { data } = await api.get("/admin/library-assets", {
      params: Object.fromEntries(Object.entries(params).filter(([, v]) => v)),
    });
    return data;
  },

  async upload(form: FormData): Promise<string> {
    const { data } = await api.post<{ message: string }>(
      "/admin/library-assets",
      form,
    );
    return data.message;
  },

  async approve(id: string): Promise<void> {
    await api.post(`/admin/library-assets/${id}/approve`);
  },

  async disable(id: string, reason: string): Promise<void> {
    await api.post(`/admin/library-assets/${id}/disable`, { reason });
  },

  async remove(id: string): Promise<void> {
    await api.delete(`/admin/library-assets/${id}`);
  },

  fileUrl(id: string): string {
    return `${config.apiUrl}/admin/library-assets/${id}/file`;
  },
};
