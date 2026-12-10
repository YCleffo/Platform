# Docker maintenance

[Русский](DOCKER_MAINTENANCE.md) · English

## Image diagnosis

Check Compose using `docker compose config --quiet` and use `docker buildx build --check` for individual Dockerfile. If the image depends on another build target through a named context, build both services via Compose. Verify the final image by its digest. [Image security](IMAGE_SECURITY.en.md).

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

## Compression `docker_data.vhdx` (WSL 2)

Dynamic virtual disk `docker_data.vhdx` is not compressed automatically after `docker builder prune` / `docker image prune`. The system disk `main\ext4.vhdx` (~96 MB, root distribution `docker-desktop`) should not be touched.

1. While Docker Desktop **is running**, release the freed up ext4 blocks via `fstrim`:

```powershell
wsl -d docker-desktop fstrim -v /mnt/docker-desktop-disk
```

2. Fully quit Docker Desktop using **Quit Docker Desktop** in the system tray.
3. Stop WSL:

```powershell
wsl --shutdown
```

4. In PowerShell **as an administrator** execute via `diskpart`:

```powershell
diskpart
```

Inside `diskpart`:

```text
select vdisk file="D:\Docker\disk\docker_data.vhdx"
attach vdisk readonly
compact vdisk
detach vdisk
exit
```

5. Run Docker Desktop.
