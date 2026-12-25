Numbered .sql files here run once on each site during an update.
They must only add things, so older code keeps working after a rollback.
Each file runs in number order, then db_version is saved.
