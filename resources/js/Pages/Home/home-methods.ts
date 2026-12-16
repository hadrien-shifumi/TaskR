import type { ProjectCard } from './home-types';

/** Active projects as the id/name options the quick-create issue dialog
 *  expects — the card's health payload is dropped on the way. */
export function toProjectOptions(projects: ProjectCard[]): { id: string; name: string }[] {
    return projects.map((project) => ({ id: project.id, name: project.name }));
}
