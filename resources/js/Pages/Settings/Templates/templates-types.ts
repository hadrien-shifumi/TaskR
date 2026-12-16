/** One row of the templates table, exactly as the responder presents it. */
export interface TemplateRow {
    id: string;
    name: string;
    description: string | null;
    priority: string | null;
    labels: { id: string; name: string }[];
}

/** A workspace label option feeding the dialog's label picker. */
export interface LabelOption {
    id: string;
    name: string;
    color: string;
}

/** Inertia props of the settings templates page. */
export type PageProps = {
    templates: TemplateRow[];
    labels: LabelOption[];
};
