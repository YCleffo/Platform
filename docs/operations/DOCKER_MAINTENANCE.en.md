# Docker maintenance

[Русский](DOCKER_MAINTENANCE.md) · English

## Image diagnosis

Check the selected configuration with `docker compose config --quiet`. Use Compose for services that depend on other build targets. When calling Buildx directly for Core `prod` and Commercial `app` or `dev`, supply the license directory as a named context. Run these checks from the repository root to validate the Dockerfiles without publishing an image.

```powershell
docker buildx build --check --build-context server-notices=infra/licenses --target prod --file apps/backend/docker/Dockerfile apps/backend
docker buildx build --check --build-context server-notices=infra/licenses --target app --file apps/control-plane/docker/Dockerfile apps/control-plane
```

Verify the contents of the resulting image by digest. See [image security](IMAGE_SECURITY.en.md).

## Working and service volumes

PostgreSQL declares a volume at `/var/lib/postgresql`. Mounting only the sub-directory does not replace the parent volume. Service containers for migrations and backups do not require a permanent PostgreSQL cluster.

Before cleaning up, save the volumes of Core database, Commercial database, Redis, and object store. Compare the volume names with the active Compose configuration and ensure backup copies are accessible.

## How to clean up the environment

First, match objects with containers, including stopped ones:

```powershell
docker ps -a
docker volume ls
docker system df
docker ps -a --filter volume=VOLUME_NAME
docker volume inspect VOLUME_NAME
```

A volume with no attached containers can still contain working data. Use exact, verified names for removal. `docker volume rm VOLUME_NAME` refuses to remove an attached volume. Do not run `docker system prune --volumes` for this installation.

Unused backup and provisioner images can be removed after checking the build. Compose rebuilds them when the corresponding profile is enabled. Keep the main project's PostgreSQL image and images referenced by running containers. The `<none>` tag alone is not evidence that an image is disposable.

If the network of a stopped project was deleted, recreate its containers with `docker compose up -d --force-recreate --wait` after checking configuration and connections to working volumes.

## Compacting `docker_data.vhdx` on WSL 2

Removing images or build cache may leave the dynamic disk file at its previous size on the host. Compact it only in an agreed maintenance window. The path `D:\Docker\disk\docker_data.vhdx` below is an example. Check the VM backend and [actual Docker Desktop data disk location](https://docs.docker.com/desktop/settings-and-maintenance/backup-and-restore/). The default WSL 2 path is `%LOCALAPPDATA%\Docker\wsl\disk\docker_data.vhdx`. Leave distribution system disks alone.

1. Save your work in all WSL distributions, verify your backups, shut down workloads cleanly and quit Docker Desktop completely.
2. [Shutting down WSL](https://learn.microsoft.com/en-us/windows/wsl/basic-commands#shutdown) terminates **all** running distributions. Confirm that this is safe before running the command.

```powershell
wsl --shutdown
```

3. Back up the offline disk file to a safe location. Run `diskpart` from an elevated PowerShell prompt. Substitute the verified absolute path and check the disk details.

```text
select vdisk file="D:\Docker\disk\docker_data.vhdx"
detail vdisk
```

4. Continue only if this is the intended dynamically expanding disk and it is detached or attached read-only. See [Microsoft’s requirements](https://learn.microsoft.com/en-us/windows-server/administration/windows-commands/compact-vdisk).

```text
compact vdisk
exit
```

5. Start Docker Desktop. Check the volume mounts and service readiness.
