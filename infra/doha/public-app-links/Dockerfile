FROM python:3.13-alpine@sha256:2dafa4c95926379dcc636436837cce19e084c7c42cf65f141e011529febca06e
WORKDIR /app
COPY association_server.py test_association_server.py /app/
RUN python -m unittest -v test_association_server
USER 65534:65534
ENTRYPOINT ["python","-B","/app/association_server.py"]
