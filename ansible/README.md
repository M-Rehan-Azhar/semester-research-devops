# Ansible - runtime configuration of the application containers

Runs on the Docker host (the EC2 instance) and reaches every container through `docker exec`.

```bash
sudo apt-get install -y ansible            # Ubuntu 24.04: includes the community.docker collection
cd ~/semester-research-devops/ansible
ansible all -m raw -a "hostname"           # connectivity check (all 3 containers)
ansible-playbook install_monitoring.yml    # run 1: installs curl, htop, net-tools  -> changed=1 per container
ansible-playbook install_monitoring.yml    # run 2: idempotent                      -> changed=0
```

| File | Purpose |
|---|---|
| `inventory.ini` | the three running containers, grouped (frontend / backend / model), `community.docker.docker` connection |
| `install_monitoring.yml` | installs missing diagnostic tools with each image's package manager (apt / apk), verifies versions and that each service still answers |
| `ansible.cfg` | local defaults (inventory path, readable YAML output) |

Packages installed this way live in the container's writable layer: they disappear when a container is recreated
(`docker compose up --build`), so re-run the playbook after a redeploy.
