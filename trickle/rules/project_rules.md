# Project Rules

## Maintenance
- Whenever the project structure or key features are updated, check if `trickle/notes/README.md` needs to be updated.
- Keep components small and focused.
- Use `data-name` attributes for easier identification.

## Code Style
- Use React functional components with Hooks.
- Use TailwindCSS for styling.
- Use Lucide icons with `icon-{name}` format.

## Architecture
- Multi-page application structure:
  - `index.html`: Login
  - `dashboard.html`: Main Application
- Data Source: Trickle Database (tables: user, task, meeting, leave_request).