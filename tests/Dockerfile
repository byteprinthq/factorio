# The image for the pretended server of tests/game.py: it runs the start command the way the usual images do.
# docker build -t byteprint-factorio-test:1 tests
FROM byteprint-game:1
COPY game.py archive.py /opt/
USER root
RUN python3 /opt/archive.py /opt/program.tar.xz
CMD ["bash", "-c", "cd /home/container; chmod +x bin/x64/factorio 2>/dev/null; START=$(echo ${STARTUP} | sed -e 's/{{/${/g' -e 's/}}/}/g'); eval \"${START}\""]
